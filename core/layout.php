<?php
// Layout helper functions

function renderLayout(string $role, string $pageTitle, string $content, array $user, array $navItems = []): void {
    $siteName = setting('site_name', 'mailszo.com');
    $siteUrl = SITE_URL;
    $unreadNotifs = unreadNotifications($user['id']);
    $unreadMsgs = unreadMessages($user['id']);
    $flash = getFlash();
    $avatarLetter = strtoupper(substr($user['username'], 0, 1));

    // User theme preference — cookie wins (set instantly by JS), DB is fallback
    $cookieTheme = in_array($_COOKIE['pref_theme'] ?? '', ['dark','light']) ? $_COOKIE['pref_theme'] : null;
    $globalDefaultTheme = in_array(setting('default_theme', 'dark'), ['dark','light']) ? setting('default_theme', 'dark') : 'dark';
    $userTheme   = $cookieTheme ?? (isset($user['theme']) && in_array($user['theme'], ['dark','light']) ? $user['theme'] : $globalDefaultTheme);

    // Dashboard design theme (Voluum / RedTrack / etc.)
    if (!function_exists('resolveTheme')) require_once __DIR__ . '/theme.php';
    $dashTheme    = resolveTheme($user);
    $themeCssUrl  = getThemeCssUrl($dashTheme);
    $themeMeta    = getThemeMeta($dashTheme);
    $allowUserThemeSwitch = setting('allow_user_theme', '1') === '1';

    // Favicon / branding
    $faviconPath = setting('favicon_path', '/assets/img/favicon.png?v=20261206');
    $logoPath = setting('logo_path', '');

    // Notifications for dropdown
    $notifStmt = db()->prepare("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 8");
    $notifStmt->execute([$user['id']]);
    $notifications = $notifStmt->fetchAll();

    // Unread news count
    try {
        $targetRole = in_array($role, ['admin','manager']) ? 'all' : $role;
        $newsStmt = db()->prepare("SELECT COUNT(*) FROM news WHERE status='published' AND (target_role='all' OR target_role=?) AND created_at > COALESCE((SELECT MAX(last_login) FROM users WHERE id=?),'1970-01-01')");
        $newsStmt->execute([$targetRole, $user['id']]);
        $newNewsCount = (int)$newsStmt->fetchColumn();
    } catch (Exception $e) { $newNewsCount = 0; }

    $currentPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

    // Impersonation banner
    $isImpersonating = isset($_SESSION['impersonated_by']);
    $impersonatorName = '';
    if ($isImpersonating) {
        try {
            $is = db()->prepare("SELECT username FROM users WHERE id=?");
            $is->execute([$_SESSION['impersonated_by']]);
            $impersonatorName = (string)$is->fetchColumn();
        } catch (Exception $e) {}
    }

    ob_start();
    ?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= e($userTheme) ?>" data-theme-id="<?= e($dashTheme) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($pageTitle) ?> – <?= e($siteName) ?></title>
<?php if ($faviconPath): ?>
<link rel="icon" href="<?= e($faviconPath) ?>">
<?php else: ?>
<link rel="icon" type="image/png" href="/assets/img/favicon.png?v=20261206">
<link rel="apple-touch-icon" href="/assets/img/favicon.png?v=20261206">
<?php endif; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= $siteUrl ?>/assets/css/style.css?v=5.1">
<link rel="stylesheet" href="<?= e($siteUrl . $themeCssUrl) ?>?v=<?= @filemtime(__DIR__ . '/..' . $themeCssUrl) ?: '5.4' ?>">
<link rel="stylesheet" href="<?= $siteUrl ?>/assets/css/edgecash-pro.css?v=5.4">
<meta name="current-theme" content="<?= e($dashTheme) ?>">
</head>
<body class="theme-<?= e($userTheme) ?> dash-theme-<?= e($dashTheme) ?>">

<?php if ($isImpersonating): ?>
<div class="impersonate-bar">
  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
  You are viewing as <strong><?= e($user['username']) ?></strong> (<?= e($user['role']) ?>). Logged in as: <strong><?= e($impersonatorName) ?></strong>
  <a href="<?= $siteUrl ?>/admin/impersonate-exit" class="btn btn-xs btn-warning" style="margin-left:12px">Exit Impersonation</a>
</div>
<?php endif; ?>

<div class="sidebar-overlay" id="sidebarOverlay"></div>
<div class="app-layout">

<!-- ── SIDEBAR ── -->
<aside class="sidebar" id="sidebar">
  <div class="sidebar-header">
    <div style="flex:1;min-width:0">
      <?php if ($logoPath && file_exists($_SERVER['DOCUMENT_ROOT'] . $logoPath)): ?>
      <img src="<?= e($logoPath) ?>" alt="<?= e($siteName) ?>" style="max-height:36px;max-width:160px;object-fit:contain<?= $userTheme === 'dark' ? ';filter:brightness(0) invert(1)' : '' ?>">
      <?php else: ?>
      <div class="sidebar-logo"><?= e($siteName) ?></div>
      <?php endif; ?>
    </div>
    <span class="sidebar-badge"><?= ucfirst($role) ?></span>
  </div>

  <div class="sidebar-menu-tools">
    <div class="sidebar-filter-wrap">
      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
      <input type="text" id="sidebarMenuFilter" class="sidebar-filter-input" placeholder="Find menu option..." autocomplete="off">
    </div>
    <button type="button" id="sidebarToggleAll" class="sidebar-collapse-btn" title="Expand / Collapse all sections" aria-label="Expand or collapse all sections">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="7 13 12 18 17 13"/><polyline points="7 6 12 11 17 6"/></svg>
    </button>
  </div>

  <nav class="sidebar-nav" id="sidebarNav" data-role="<?= e($role) ?>">
    <?php
      $currentTab = (string)($_GET['tab'] ?? '');
      foreach ($navItems as $gIdx => $group):
        $groupKey = $group['key'] ?? ('grp_' . $gIdx);
        $groupAccent = $group['accent'] ?? '#3b82f6';
        $groupBadgeTotal = 0;
        $groupHasActive = false;
        $renderedItems = [];
        foreach ($group['items'] as $item) {
            if (isset($item['query_tab'])) {
                $targetTab = (string)$item['query_tab'];
                $baseHref = parse_url($item['href'], PHP_URL_PATH);
                if ($targetTab === '' || $targetTab === 'monitor') {
                    $isActive = (rtrim($currentPath, '/') === rtrim($baseHref, '/') && ($currentTab === '' || $currentTab === 'monitor'));
                } else {
                    $isActive = (rtrim($currentPath, '/') === rtrim($baseHref, '/') && $currentTab === $targetTab);
                }
            } elseif (!empty($item['exact'])) {
                $isActive = (rtrim($currentPath, '/') === rtrim($item['href'], '/'));
            } else {
                $isActive = (rtrim($currentPath, '/') === rtrim($item['href'], '/'))
                    || (isset($item['match']) && str_starts_with($currentPath, $item['match']));
            }
            if ($isActive) $groupHasActive = true;
            if (!empty($item['badge']) && is_numeric($item['badge'])) {
                $groupBadgeTotal += (int)$item['badge'];
            }
            $item['_active'] = $isActive;
            $renderedItems[] = $item;
        }
        $defaultCollapsed = !empty($group['collapsed']) && !$groupHasActive;
    ?>
    <div class="nav-group <?= $groupHasActive ? 'has-active' : '' ?> <?= $defaultCollapsed ? 'is-collapsed' : '' ?>" data-group-key="<?= e($groupKey) ?>" style="--group-accent:<?= e($groupAccent) ?>">
      <?php if (isset($group['label'])):
        $groupIcon = $group['icon'] ?? '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/>';
      ?>
      <button type="button" class="nav-group-header" aria-expanded="<?= $defaultCollapsed ? 'false' : 'true' ?>">
        <span class="nav-group-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?= $groupIcon ?></svg>
        </span>
        <span class="nav-group-title"><?= e($group['label']) ?></span>
        <?php if ($groupBadgeTotal > 0): ?>
        <span class="nav-group-badge"><?= $groupBadgeTotal ?></span>
        <?php else: ?>
        <span class="nav-group-count"><?= count($renderedItems) ?></span>
        <?php endif; ?>
        <svg class="nav-group-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
      </button>
      <?php endif; ?>
      <div class="nav-group-items">
        <?php foreach ($renderedItems as $item): ?>
        <a href="<?= e($item['href']) ?>" class="nav-item <?= $item['_active'] ? 'active' : '' ?>" data-search="<?= e(strtolower(($group['label'] ?? '') . ' ' . $item['label'] . ' ' . ($item['keywords'] ?? ''))) ?>">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <?= $item['icon'] ?>
          </svg>
          <span><?= e($item['label']) ?></span>
          <?php if (!empty($item['badge'])): ?>
          <span class="nav-badge"><?= $item['badge'] ?></span>
          <?php endif; ?>
        </a>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endforeach; ?>
    <div id="sidebarNoMatch" class="sidebar-no-match">No matching menu option</div>
  </nav>

  <div class="sidebar-footer">
    <a href="<?= $siteUrl ?>/logout" class="sidebar-user" data-confirm="Sign out?">
      <div class="avatar"><?= $avatarLetter ?></div>
      <div class="sidebar-user-info">
        <div class="sidebar-user-name"><?= e($user['username']) ?></div>
        <div class="sidebar-user-role"><?= e($user['role']) ?></div>
      </div>
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color:var(--text-muted)">
        <path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4M16 17l5-5-5-5M21 12H9"/>
      </svg>
    </a>
  </div>
</aside>

<!-- ── MAIN ── -->
<div class="main-content">
  <!-- Topbar -->
  <header class="topbar">
    <button class="hamburger" id="hamburger" aria-label="Toggle menu">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 12h18M3 6h18M3 18h18"/></svg>
    </button>
    <div class="topbar-title" style="flex-shrink:0">
      <?= e($pageTitle) ?>
      <span id="liveClock"></span>
    </div>
    <div class="ec-search-wrap">
      <svg class="ec-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
      <input type="text" id="ecQuickSearch" class="ec-search-input" placeholder="Search pages &amp; tools... (Ctrl + K)" autocomplete="off">
      <div id="ecQuickResults" class="ec-search-results"></div>
    </div>
    <div class="topbar-actions">
      <?php if ($role === 'affiliate'): ?>
      <div style="display:flex;align-items:center;gap:8px;padding:6px 12px;background:var(--bg-card);border:1px solid var(--border);border-radius:8px;font-size:13px">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 100 7h5a3.5 3.5 0 110 7H6"/></svg>
        <span style="color:var(--text-muted)">Balance:</span>
        <strong style="color:#10b981"><?= formatMoney((float)$user['balance']) ?></strong>
      </div>
      <?php endif; ?>
      <?php if ($role === 'manager'): ?>
      <div style="display:flex;align-items:center;gap:8px;padding:6px 12px;background:var(--bg-card);border:1px solid var(--border);border-radius:8px;font-size:13px">
        <span style="color:var(--text-muted)">Commission:</span>
        <strong style="color:#10b981"><?= formatMoney((float)($user['manager_balance'] ?? 0)) ?></strong>
      </div>
      <?php endif; ?>

      <!-- Theme Toggle -->
      <button class="icon-btn" id="themeToggle" title="Toggle dark/light mode">
        <svg id="themeIconDark" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="<?= $userTheme === 'dark' ? '' : 'display:none' ?>"><path d="M21 12.79A9 9 0 1111.21 3 7 7 0 0021 12.79z"/></svg>
        <svg id="themeIconLight" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="<?= $userTheme === 'light' ? '' : 'display:none' ?>"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>
      </button>

      <!-- Notifications -->
      <div style="position:relative">
        <button class="icon-btn" id="notifBtn" title="Notifications">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 01-3.46 0"/></svg>
          <?php if ($unreadNotifs > 0): ?>
          <span class="badge-dot" style="position:absolute;top:-3px;right:-3px;width:10px;height:10px;background:var(--red);border-radius:50%;border:2px solid var(--bg-secondary)"></span>
          <?php endif; ?>
        </button>
        <div class="notif-dropdown" id="notifDropdown" onclick="event.stopPropagation()">
          <div class="notif-header">
            <span style="font-size:13px;font-weight:600">Notifications</span>
            <?php if ($unreadNotifs > 0): ?>
            <a href="/<?= $role ?>/notifications?mark_read=1" style="font-size:11px;color:var(--purple-light)">Mark all read</a>
            <?php endif; ?>
          </div>
          <div id="notifList">
          <?php if (empty($notifications)): ?>
          <div class="notif-item"><p style="color:var(--text-muted);font-size:13px">No notifications</p></div>
          <?php else: ?>
          <?php foreach ($notifications as $n): ?>
          <div class="notif-item <?= $n['is_read'] ? '' : 'unread' ?>">
            <div class="notif-dot <?= e($n['type']) ?>"></div>
            <div style="flex:1">
              <div style="font-size:13px;font-weight:600;color:var(--text-primary)"><?= e($n['title']) ?></div>
              <div style="font-size:12px;color:var(--text-muted);margin-top:2px"><?= e(substr((string)($n['message'] ?? ''), 0, 60)) ?></div>
              <div style="font-size:11px;color:var(--text-muted);margin-top:4px"><?= timeAgo($n['created_at']) ?></div>
            </div>
          </div>
          <?php endforeach; ?>
          <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Profile -->
      <a href="/<?= $role ?>/profile" class="icon-btn">
        <div class="avatar" style="width:28px;height:28px;font-size:11px"><?= $avatarLetter ?></div>
      </a>
    </div>
  </header>

  <!-- Flash Messages -->
  <?php if ($flash): ?>
  <div style="padding:0 24px;margin-top:16px">
    <div class="alert alert-<?= $flash['type'] ?>" data-auto-hide>
      <?= e($flash['msg']) ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- Page Content -->
  <div class="page-content">
    <?= $content ?>
  </div>

  <footer style="padding:16px 24px;border-top:1px solid var(--border);text-align:center;font-size:11px;color:var(--text-muted)">
    <?= e($siteName) ?> &copy; <?= date('Y') ?> · All rights reserved
  </footer>
</div>
</div>

<!-- Live Chat Widget -->
<?php if ($role !== 'admin'): ?>
<div class="chat-widget">
  <div class="chat-window" id="chatWindow">
    <div class="chat-win-header">
      <div class="avatar" style="width:32px;height:32px;font-size:12px">S</div>
      <div style="flex:1">
        <div style="font-size:13px;font-weight:600">Support Chat</div>
        <div style="font-size:11px;color:var(--green);display:flex;align-items:center;gap:4px">
          <div class="status-dot active" style="width:6px;height:6px"></div> Online
        </div>
      </div>
      <button id="chatCloseBtn" style="background:none;border:none;color:var(--text-muted);cursor:pointer;font-size:18px">&times;</button>
    </div>
    <div class="chat-messages" id="chatMessages">
      <div class="chat-msg recv">
        <div>👋 Hi <?= e($user['username']) ?>! How can we help you today?</div>
      </div>
    </div>
    <div class="chat-input-area">
      <input type="text" id="chatInput" class="form-control" placeholder="Type a message..." style="font-size:13px">
      <button id="chatSendBtn" class="btn btn-primary btn-sm btn-icon">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 2L11 13M22 2L15 22 11 13 2 9l20-7z"/></svg>
      </button>
    </div>
  </div>
  <button class="chat-bubble" id="chatToggle" type="button">
    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>
    <?php if ($unreadMsgs > 0): ?>
    <span class="unread-dot"><?= $unreadMsgs ?></span>
    <?php endif; ?>
  </button>
</div>
<?php endif; ?>

<script>
  window.currentUserId = <?= $user['id'] ?>;
  window.siteUrl = '<?= e($siteUrl) ?>';
  window.currentRole = '<?= e($role) ?>';
  window.apiKey = '<?= e($user['api_key'] ?? '') ?>';
  window.userTheme = '<?= e($userTheme) ?>';
</script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="<?= $siteUrl ?>/assets/js/app.js?v=<?= @filemtime(__DIR__.'/../assets/js/app.js') ?: '5.4' ?>"></script>
<script>
(function(){
  var inp = document.getElementById('ecQuickSearch');
  var res = document.getElementById('ecQuickResults');
  if (!inp || !res) return;
  function getItems() {
    return Array.from(document.querySelectorAll('.sidebar-nav .nav-item')).map(function(a){
      var clone = a.cloneNode(true);
      clone.querySelectorAll('.nav-badge, svg').forEach(function(n){ n.remove(); });
      return { label: clone.textContent.trim(), href: a.getAttribute('href') };
    }).filter(function(x){ return x.label && x.href; });
  }
  function render(q) {
    var term = (q || '').trim().toLowerCase();
    var list = getItems().filter(function(i){ return !term || i.label.toLowerCase().indexOf(term) !== -1; }).slice(0, 10);
    if (!list.length) {
      res.innerHTML = '<div style="padding:10px 12px;font-size:12.5px;color:var(--text-muted)">No matching pages</div>';
    } else {
      res.innerHTML = list.map(function(i){
        return '<a class="ec-search-item" href="' + i.href + '">' + i.label.replace(/</g,'&lt;') + '</a>';
      }).join('');
    }
    res.classList.add('open');
  }
  inp.addEventListener('focus', function(){ render(inp.value); });
  inp.addEventListener('input', function(){ render(inp.value); });
  document.addEventListener('click', function(e){
    if (!inp.contains(e.target) && !res.contains(e.target)) res.classList.remove('open');
  });
  document.addEventListener('keydown', function(e){
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
      e.preventDefault(); inp.focus(); inp.select();
    } else if (e.key === 'Escape') {
      res.classList.remove('open'); inp.blur();
    }
  });
})();

// Collapsible categorized sidebar menu groups + live menu filter
(function(){
  var nav = document.getElementById('sidebarNav');
  if (!nav) return;
  var role = nav.getAttribute('data-role') || 'user';
  var storeKey = 'ec_nav_collapsed_' + role;
  var saved = {};
  try { saved = JSON.parse(localStorage.getItem(storeKey) || '{}') || {}; } catch (e) { saved = {}; }

  var groups = Array.from(nav.querySelectorAll('.nav-group'));
  groups.forEach(function(grp){
    var key = grp.getAttribute('data-group-key') || '';
    var hasActive = grp.classList.contains('has-active');
    if (hasActive) {
      grp.classList.remove('is-collapsed');
    } else if (Object.prototype.hasOwnProperty.call(saved, key)) {
      grp.classList.toggle('is-collapsed', !!saved[key]);
    }
    var hdr = grp.querySelector('.nav-group-header');
    if (hdr) {
      hdr.setAttribute('aria-expanded', grp.classList.contains('is-collapsed') ? 'false' : 'true');
      hdr.addEventListener('click', function(){
        var collapsed = grp.classList.toggle('is-collapsed');
        hdr.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        saved[key] = collapsed;
        try { localStorage.setItem(storeKey, JSON.stringify(saved)); } catch (e) {}
      });
    }
  });

  // Auto-scroll active nav item smoothly into view inside sidebar
  var activeLink = nav.querySelector('.nav-item.active');
  if (activeLink && activeLink.scrollIntoView) {
    setTimeout(function(){ activeLink.scrollIntoView({ block: 'nearest' }); }, 60);
  }

  // Expand / Collapse all toggle
  var toggleAllBtn = document.getElementById('sidebarToggleAll');
  if (toggleAllBtn) {
    toggleAllBtn.addEventListener('click', function(){
      var anyCollapsed = groups.some(function(g){ return g.classList.contains('is-collapsed'); });
      groups.forEach(function(g){
        var key = g.getAttribute('data-group-key') || '';
        var collapse = !anyCollapsed;
        g.classList.toggle('is-collapsed', collapse);
        var hdr = g.querySelector('.nav-group-header');
        if (hdr) hdr.setAttribute('aria-expanded', collapse ? 'false' : 'true');
        saved[key] = collapse;
      });
      try { localStorage.setItem(storeKey, JSON.stringify(saved)); } catch (e) {}
    });
  }

  // Instant sidebar filter
  var filterInp = document.getElementById('sidebarMenuFilter');
  var noMatchEl = document.getElementById('sidebarNoMatch');
  if (filterInp) {
    filterInp.addEventListener('input', function(){
      var q = filterInp.value.trim().toLowerCase();
      var visibleTotal = 0;
      groups.forEach(function(g){
        var items = Array.from(g.querySelectorAll('.nav-item'));
        var visibleInGroup = 0;
        items.forEach(function(a){
          var hay = (a.getAttribute('data-search') || a.textContent || '').toLowerCase();
          var ok = !q || hay.indexOf(q) !== -1;
          a.classList.toggle('is-hidden', !ok);
          if (ok) visibleInGroup++;
        });
        g.classList.toggle('is-hidden', q !== '' && visibleInGroup === 0);
        if (q !== '' && visibleInGroup > 0) {
          g.classList.remove('is-collapsed');
        } else if (q === '') {
          var key = g.getAttribute('data-group-key') || '';
          var hasActive = g.classList.contains('has-active');
          g.classList.toggle('is-collapsed', !hasActive && !!saved[key]);
        }
        visibleTotal += visibleInGroup;
      });
      if (noMatchEl) noMatchEl.style.display = (q !== '' && visibleTotal === 0) ? 'block' : 'none';
    });
  }
})();
</script>
<?php if (!empty($_SESSION['auto_copy_short_url'])): $autoCopyUrl = $_SESSION['auto_copy_short_url']; unset($_SESSION['auto_copy_short_url']); ?>
<script>
(function(){
  var u = <?= json_encode((string)$autoCopyUrl) ?>;
  if (!u) return;
  function fb(){
    try {
      var ta = document.createElement('textarea');
      ta.value = u; ta.style.position = 'fixed'; ta.style.opacity = '0';
      document.body.appendChild(ta); ta.select(); ta.setSelectionRange(0, 99999);
      document.execCommand('copy'); document.body.removeChild(ta);
    } catch (e) {}
  }
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(u).catch(fb);
  } else { fb(); }
})();
</script>
<?php endif; ?>
</body>
</html>
<?php
    echo ob_get_clean();
}

// ── Common nav definitions ──
function adminNav(array $user): array {
    $fraudCount = 0;
    $pendingPayments = 0;
    $pendingCampaigns = 0;
    $pendingEmailChanges = 0;
    $pendingKyc = 0;
    $deadLetterCount = 0;
    try {
        try {
            $fraudCount = (int)db()->query("SELECT COUNT(*) FROM fraud_events WHERE DATE(created_at)=CURDATE() AND (action_taken IN ('block','restrict') OR risk_score>=60)")->fetchColumn();
        } catch (Throwable $fe) {
            $fraudCount = (int)db()->query("SELECT COUNT(*) FROM fraud_logs WHERE DATE(created_at)=CURDATE()")->fetchColumn();
        }
        $pendingPayments = (int)db()->query("SELECT COUNT(*) FROM payment_requests WHERE status='pending'")->fetchColumn();
        $pendingCampaigns = (int)db()->query("SELECT COUNT(*) FROM campaigns WHERE status='pending'")->fetchColumn();
        $pendingEmailChanges = (int)db()->query("SELECT COUNT(*) FROM email_change_requests WHERE status='pending'")->fetchColumn();
        try { $pendingKyc = (int)db()->query("SELECT COUNT(*) FROM affiliate_kyc_submissions WHERE status='pending'")->fetchColumn(); } catch (Throwable $e) {}
        try { $deadLetterCount = (int)db()->query("SELECT COUNT(*) FROM outbound_delivery_queue WHERE status='dead_letter'")->fetchColumn(); } catch (Throwable $e) {}
    } catch (Exception $e) {}

    $groups = [
        ['key' => 'admin_overview', 'label' => 'Dashboard & Reports', 'accent' => '#3b82f6', 'icon' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>', 'items' => [
            ['href' => '/admin', 'exact' => true, 'icon' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/>', 'label' => 'Dashboard', 'keywords' => 'home overview kpi summary'],
            ['href' => '/admin/analytics', 'icon' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>', 'label' => 'Live Analytics', 'match' => '/admin/analytics', 'keywords' => 'charts graphs trends'],
            ['href' => '/admin/reports', 'icon' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/>', 'label' => 'Performance Reports', 'match' => '/admin/reports', 'keywords' => 'epc cr revenue stats'],
            ['href' => '/admin/pivot-reports', 'icon' => '<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="21" x2="9" y2="9"/>', 'label' => 'Pivot Reports', 'match' => '/admin/pivot-reports', 'keywords' => 'breakdown subid geo device'],
        ]],
        ['key' => 'admin_users', 'label' => 'Users & Partners', 'accent' => '#8b5cf6', 'icon' => '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/>', 'items' => [
            ['href' => '/admin/affiliates', 'icon' => '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/>', 'label' => 'Affiliates', 'match' => '/admin/affiliates', 'keywords' => 'publishers users assign manager'],
            ['href' => '/admin/advertisers', 'icon' => '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 00-2-2h-4a2 2 0 00-2 2v16"/>', 'label' => 'Advertisers', 'match' => '/admin/advertisers', 'keywords' => 'brands clients merchants'],
            ['href' => '/admin/managers', 'icon' => '<path d="M12 2a3 3 0 100 6 3 3 0 000-6zM19 7a2 2 0 100 4 2 2 0 000-4zM5 7a2 2 0 100 4 2 2 0 000-4zM3 20a7 7 0 0114 0"/>', 'label' => 'Account Managers', 'match' => '/admin/managers', 'keywords' => 'am default manager team'],
            ['href' => '/admin/email-changes', 'icon' => '<path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/>', 'label' => 'Email Change Requests', 'badge' => $pendingEmailChanges > 0 ? $pendingEmailChanges : '', 'match' => '/admin/email-changes', 'keywords' => 'approval account email'],
            ['href' => '/admin/login-logs', 'icon' => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/>', 'label' => 'Login History', 'match' => '/admin/login-logs', 'keywords' => 'sessions ip sign in'],
        ]],
        ['key' => 'admin_offers', 'label' => 'Offers & Marketing', 'accent' => '#10b981', 'icon' => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 01-2.83 0L2 12V2h10l8.59 8.59a2 2 0 010 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>', 'items' => [
            ['href' => '/admin/offers', 'icon' => '<path d="M20 7H4a2 2 0 00-2 2v10a2 2 0 002 2h16a2 2 0 002-2V9a2 2 0 00-2-2z"/><path d="M16 21V5a2 2 0 00-2-2h-4a2 2 0 00-2 2v16"/>', 'label' => 'Offers', 'match' => '/admin/offers', 'keywords' => 'cpa cpl payout caps'],
            ['href' => '/admin/campaigns', 'icon' => '<path d="M3 3h18v18H3z"/><path d="M8 12h8M12 8v8"/>', 'label' => 'Campaigns', 'badge' => $pendingCampaigns > 0 ? $pendingCampaigns : '', 'match' => '/admin/campaigns', 'keywords' => 'tracking links approvals'],
            ['href' => '/admin/smartlinks', 'icon' => '<path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/>', 'label' => 'Smartlinks', 'match' => '/admin/smartlinks', 'keywords' => 'rotator routing geo'],
            ['href' => '/admin/prelanders', 'icon' => '<path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/>', 'label' => 'Prelanders', 'match' => '/admin/prelanders', 'keywords' => 'landing pages funnels'],
            ['href' => '/admin/promo-codes', 'icon' => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 01-2.83 0L2 12V2h10l8.59 8.59a2 2 0 010 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>', 'label' => 'Promo Codes', 'match' => '/admin/promo-codes', 'keywords' => 'coupons vouchers'],
            ['href' => '/admin/creatives', 'icon' => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>', 'label' => 'Creatives Library', 'match' => '/admin/creatives', 'keywords' => 'banners ads assets'],
            ['href' => '/admin/offer-feeds', 'icon' => '<polyline points="16 3 21 3 21 8"/><line x1="4" y1="20" x2="21" y2="3"/><polyline points="21 16 21 21 16 21"/>', 'label' => 'Feeds, FX & Tiers', 'match' => '/admin/offer-feeds', 'keywords' => 'api sync currency'],
        ]],
        ['key' => 'admin_tracking', 'label' => 'Live Traffic & Logs', 'accent' => '#06b6d4', 'icon' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>', 'items' => [
            ['href' => '/admin/conversions', 'icon' => '<polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/>', 'label' => 'Conversions', 'match' => '/admin/conversions', 'keywords' => 'leads sales approve reject'],
            ['href' => '/admin/reconciliation', 'icon' => '<path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M9 15l2 2 4-4"/>', 'label' => 'CSV Reconciliation', 'match' => '/admin/reconciliation', 'keywords' => 'bulk upload csv approve reject adjust advertiser'],
            ['href' => '/admin/clicks', 'icon' => '<path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7"/>', 'label' => 'Clicks Log', 'match' => '/admin/clicks', 'keywords' => 'visits click_id subid'],
            ['href' => '/admin/auto-hide', 'icon' => '<path d="M17.94 17.94A10.07 10.07 0 0112 20c-7 0-11-8-11-8a18.45 18.45 0 015.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0112 4c7 0 11 8 11 8a18.5 18.5 0 01-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/>', 'label' => 'Auto Hide Rules', 'match' => '/admin/auto-hide', 'keywords' => 'shaving hide conversions'],
        ]],
        ['key' => 'admin_integrations', 'label' => 'Integrations & Automation', 'accent' => '#0ea5e9', 'icon' => '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>', 'items' => [
            ['href' => '/admin/postbacks', 'icon' => '<path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/>', 'label' => 'Postbacks', 'match' => '/admin/postbacks', 'keywords' => 's2s callback url'],
            ['href' => '/admin/delivery-queue', 'icon' => '<polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/>', 'label' => 'Delivery Retry Queue', 'badge' => $deadLetterCount > 0 ? $deadLetterCount : '', 'match' => '/admin/delivery-queue', 'keywords' => 'async retry dead letter webhook postback backoff'],
            ['href' => '/admin/ad-pixels', 'icon' => '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/>', 'label' => 'Ad S2S Pixels', 'match' => '/admin/ad-pixels', 'keywords' => 'facebook tiktok google capi'],
            ['href' => '/admin/webhooks', 'icon' => '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>', 'label' => 'Webhooks', 'match' => '/admin/webhooks', 'keywords' => 'events api hooks'],
            ['href' => '/admin/tracking-debugger', 'icon' => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>', 'label' => 'Tracking Debugger', 'match' => '/admin/tracking-debugger', 'keywords' => 'test click postback trace'],
            ['href' => '/admin/automation-alerts', 'icon' => '<path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9"/>', 'label' => 'Alerts & Automation', 'match' => '/admin/automation-alerts', 'keywords' => 'telegram rules caps'],
        ]],
        ['key' => 'admin_fraud', 'label' => 'Fraud Protection', 'accent' => '#ef4444', 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>', 'items' => [
            ['href' => '/admin/fraud', 'query_tab' => 'monitor', 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>', 'label' => 'Fraud Command Center', 'badge' => $fraudCount > 0 ? $fraudCount : '', 'keywords' => 'bot vpn proxy live monitor score'],
            ['href' => '/admin/fraud?tab=ipintel', 'query_tab' => 'ipintel', 'icon' => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 014 10 15.3 15.3 0 01-4 10 15.3 15.3 0 01-4-10 15.3 15.3 0 014-10z"/>', 'label' => 'IP Intelligence & Threat DB', 'keywords' => 'ip lookup asn tor datacenter vpn'],
            ['href' => '/admin/fraud?tab=affiliates', 'query_tab' => 'affiliates', 'icon' => '<path d="M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="18" y1="8" x2="23" y2="13"/><line x1="23" y1="8" x2="18" y2="13"/>', 'label' => 'Affiliate Fraud Analysis', 'keywords' => 'risk score traffic quality suspicious'],
            ['href' => '/admin/fraud?tab=rules', 'query_tab' => 'rules', 'icon' => '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/>', 'label' => 'Fraud Rules & Policies', 'keywords' => 'threshold auto block redis settings'],
            ['href' => '/admin/blocked-traffic', 'icon' => '<circle cx="12" cy="12" r="10"/><path d="M4.93 4.93l14.14 14.14"/>', 'label' => 'Blocked Traffic Log', 'match' => '/admin/blocked-traffic', 'keywords' => 'rejected filtered clicks'],
            ['href' => '/admin/subid-blacklist', 'icon' => '<circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>', 'label' => 'CTIT & Sub-ID Blacklist', 'match' => '/admin/subid-blacklist', 'keywords' => 'click to install subid block'],
            ['href' => '/admin/ip-bans', 'icon' => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/>', 'label' => 'IP Bans', 'match' => '/admin/ip-bans', 'keywords' => 'blacklist block ip'],
            ['href' => '/admin/ip-whitelist', 'icon' => '<polyline points="20 6 9 17 4 12"/>', 'label' => 'IP Whitelist', 'match' => '/admin/ip-whitelist', 'keywords' => 'allowlist trusted ip'],
        ]],
        ['key' => 'admin_payouts', 'label' => 'Payouts & Settlements', 'accent' => '#22c55e', 'icon' => '<line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/>', 'items' => [
            ['href' => '/admin/payments', 'icon' => '<rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/>', 'label' => 'Affiliate Payments', 'badge' => $pendingPayments > 0 ? $pendingPayments : '', 'match' => '/admin/payments', 'keywords' => 'withdrawals requests pay'],
            ['href' => '/admin/kyc', 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/>', 'label' => 'KYC & Tax Compliance', 'badge' => $pendingKyc > 0 ? $pendingKyc : '', 'match' => '/admin/kyc', 'keywords' => 'kyc w9 w8ben tax identity verification holdback'],
            ['href' => '/admin/crypto-payouts', 'icon' => '<circle cx="12" cy="12" r="10"/><path d="M12 6v12M8 10h8M8 14h8"/>', 'label' => 'Direct USDT Payouts', 'match' => '/admin/crypto-payouts', 'keywords' => 'trc20 crypto blockchain'],
            ['href' => '/admin/invoices', 'icon' => '<rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/><line x1="9" y1="15" x2="13" y2="15"/>', 'label' => 'Affiliate Invoices', 'match' => '/admin/invoices', 'keywords' => 'statements billing'],
            ['href' => '/admin/manager-payments', 'icon' => '<path d="M12 2v20M17 5H9.5a3.5 3.5 0 100 7h5a3.5 3.5 0 110 7H6"/>', 'label' => 'Manager Payments', 'match' => '/admin/manager-payments', 'keywords' => 'commission salary'],
            ['href' => '/admin/payout-management', 'icon' => '<path d="M12 1v22M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/>', 'label' => 'Payout Management', 'match' => '/admin/payout-management', 'keywords' => 'minimum schedule net'],
            ['href' => '/admin/payment-methods', 'icon' => '<rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/><line x1="6" y1="15" x2="10" y2="15"/>', 'label' => 'Payment Methods', 'match' => '/admin/payment-methods', 'keywords' => 'wire paypal usdt payoneer'],
        ]],
        ['key' => 'admin_billing', 'label' => 'Advertiser Billing', 'accent' => '#14b8a6', 'icon' => '<rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/>', 'items' => [
            ['href' => '/admin/advertiser-wallets', 'icon' => '<rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/>', 'label' => 'Advertiser Wallets', 'match' => '/admin/advertiser-wallets', 'keywords' => 'prepaid balance deposit'],
            ['href' => '/admin/advertiser-invoices', 'icon' => '<rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/>', 'label' => 'Advertiser Invoices', 'match' => '/admin/advertiser-invoices', 'keywords' => 'billing statements'],
        ]],
        ['key' => 'admin_comms', 'label' => 'Communications', 'accent' => '#f59e0b', 'icon' => '<path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/>', 'items' => [
            ['href' => '/admin/news', 'icon' => '<path d="M4 22h16a2 2 0 002-2V4a2 2 0 00-2-2H8a2 2 0 00-2 2v16a2 2 0 01-2 2zm0 0a2 2 0 01-2-2v-9c0-1.1.9-2 2-2h2"/><path d="M18 14h-8M15 18h-5M10 6h8"/>', 'label' => 'News & Announcements', 'match' => '/admin/news', 'keywords' => 'updates broadcast'],
            ['href' => '/admin/notifications', 'icon' => '<path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 01-3.46 0"/>', 'label' => 'Send Notification', 'match' => '/admin/notifications', 'keywords' => 'alert push message'],
            ['href' => '/admin/chat', 'icon' => '<path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/>', 'label' => 'Support Chat', 'match' => '/admin/chat', 'keywords' => 'tickets messages live help'],
        ]],
        ['key' => 'admin_system', 'label' => 'Security & System', 'accent' => '#6366f1', 'icon' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 010 2.83 2 2 0 01-2.83 0l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09A1.65 1.65 0 009 19.4a1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06A1.65 1.65 0 004.68 15a1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 012.83-2.83l.06.06A1.65 1.65 0 009 4.68a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06A1.65 1.65 0 0019.4 9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z"/>', 'items' => [
            ['href' => '/admin/security', 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>', 'label' => 'Security & 2FA', 'match' => '/admin/security', 'keywords' => 'totp authenticator password'],
            ['href' => '/admin/staff-roles', 'icon' => '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 11l-3 3-1.5-1.5"/>', 'label' => 'Admin Staff & RBAC', 'match' => '/admin/staff-roles', 'keywords' => 'roles permissions subadmin team staff'],
            ['href' => '/admin/audit-logs', 'icon' => '<path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/>', 'label' => 'Audit Trail', 'match' => '/admin/audit-logs', 'keywords' => 'activity history logs'],
            ['href' => '/admin/domains', 'icon' => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 010 20M12 2a15.3 15.3 0 000 20"/>', 'label' => 'Custom Domains', 'match' => '/admin/domains', 'keywords' => 'tracking domain ssl cname'],
            ['href' => '/admin/theme-manager', 'icon' => '<circle cx="12" cy="12" r="10"/><path d="M12 2a10 10 0 000 20"/><path d="M12 2c-2.76 4.49-2.76 13.51 0 18"/><path d="M2 12h20"/><path d="M2 12c4.49 2.76 13.51 2.76 18 0"/>', 'label' => 'Theme Manager', 'match' => '/admin/theme-manager', 'keywords' => 'ui appearance dark light'],
            ['href' => '/admin/reg-questions', 'icon' => '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/>', 'label' => 'Reg. Questions', 'match' => '/admin/reg-questions', 'keywords' => 'signup form onboarding'],
            ['href' => '/admin/seo', 'icon' => '<circle cx="12" cy="12" r="10"/><path d="M12 2a10 10 0 000 20"/><path d="M2 12h20"/>', 'label' => 'SEO Engine', 'match' => '/admin/seo', 'keywords' => 'meta sitemap robots'],
            ['href' => '/admin/settings', 'icon' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 010 2.83 2 2 0 01-2.83 0l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09A1.65 1.65 0 009 19.4a1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06A1.65 1.65 0 004.68 15a1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 012.83-2.83l.06.06A1.65 1.65 0 009 4.68a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06A1.65 1.65 0 0019.4 9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z"/>', 'label' => 'Platform Settings', 'match' => '/admin/settings', 'keywords' => 'general smtp branding config'],
            ['href' => '/admin/upgrade', 'icon' => '<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 11-2.12-9.36L23 10"/>', 'label' => 'System Upgrade', 'match' => '/admin/upgrade', 'keywords' => 'update database migrations'],
        ]],
    ];

    // Filter sidebar items for scoped admin staff roles (Super Admins with NULL role_id see everything)
    if (!empty($user['admin_role_id']) && file_exists(__DIR__ . '/services/AdminRbacService.php')) {
        require_once __DIR__ . '/services/AdminRbacService.php';
        $rbac = new AdminRbacService();
        $filtered = [];
        foreach ($groups as $g) {
            $allowed = [];
            foreach ($g['items'] as $item) {
                $path = trim((string)parse_url($item['href'], PHP_URL_PATH), '/');
                $parts = explode('/', $path);
                $slug = $parts[1] ?? 'dashboard';
                if ($rbac->canAccessPage($user, $slug)) {
                    $allowed[] = $item;
                }
            }
            if (!empty($allowed)) {
                $g['items'] = $allowed;
                $filtered[] = $g;
            }
        }
        return $filtered;
    }

    return $groups;
}

function affiliateNav(array $user): array {
    $newNewsCount = 0;
    $kycBadge = '';
    try {
        $ns = db()->prepare("SELECT COUNT(*) FROM news WHERE status='published' AND (target_role='all' OR target_role='affiliate') ORDER BY created_at DESC");
        $ns->execute();
        $newNewsCount = (int)$ns->fetchColumn();
        $kycReq = setting('kyc_required_for_payout', '1') === '1';
        $kycSt  = (string)($user['kyc_status'] ?? 'unverified');
        if ($kycReq && $kycSt !== 'approved') {
            $kycBadge = $kycSt === 'pending' ? 'Pending' : 'Required';
        }
    } catch (Exception $e) {}

    return [
        ['key' => 'aff_overview', 'label' => 'Overview & Reports', 'accent' => '#3b82f6', 'icon' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>', 'items' => [
            ['href' => '/affiliate', 'exact' => true, 'icon' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/>', 'label' => 'Dashboard', 'keywords' => 'home stats earnings'],
            ['href' => '/affiliate/reports', 'icon' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>', 'label' => 'Reports', 'match' => '/affiliate/reports', 'keywords' => 'performance epc cr'],
            ['href' => '/affiliate/pivot-reports', 'icon' => '<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="21" x2="9" y2="9"/>', 'label' => 'Pivot Reports', 'match' => '/affiliate/pivot-reports', 'keywords' => 'subid geo breakdown'],
            ['href' => '/affiliate/news', 'icon' => '<path d="M4 22h16a2 2 0 002-2V4a2 2 0 00-2-2H8a2 2 0 00-2 2v16a2 2 0 01-2 2zm0 0a2 2 0 01-2-2v-9c0-1.1.9-2 2-2h2"/>', 'label' => 'News', 'match' => '/affiliate/news', 'keywords' => 'announcements updates'],
        ]],
        ['key' => 'aff_offers', 'label' => 'Offers & Tools', 'accent' => '#10b981', 'icon' => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 01-2.83 0L2 12V2h10l8.59 8.59a2 2 0 010 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>', 'items' => [
            ['href' => '/affiliate/offers', 'icon' => '<path d="M20 7H4a2 2 0 00-2 2v10a2 2 0 002 2h16a2 2 0 002-2V9a2 2 0 00-2-2z"/>', 'label' => 'Browse Offers', 'match' => '/affiliate/offers', 'keywords' => 'marketplace cpa'],
            ['href' => '/affiliate/campaigns', 'icon' => '<path d="M3 3h18v18H3z"/><path d="M8 12h8M12 8v8"/>', 'label' => 'My Campaigns', 'match' => '/affiliate/campaigns', 'keywords' => 'tracking links approved'],
            ['href' => '/affiliate/smartlinks', 'icon' => '<path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/>', 'label' => 'Smartlinks', 'match' => '/affiliate/smartlinks', 'keywords' => 'auto optimize'],
            ['href' => '/affiliate/link-builder', 'icon' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 013 3L7 19l-4 1 1-4L16.5 3.5z"/>', 'label' => 'Link Builder', 'match' => '/affiliate/link-builder', 'keywords' => 'subid utm url generator'],
            ['href' => '/affiliate/promo-codes', 'icon' => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 01-2.83 0L2 12V2h10l8.59 8.59a2 2 0 010 2.82z"/>', 'label' => 'Promo Codes', 'match' => '/affiliate/promo-codes', 'keywords' => 'coupons'],
            ['href' => '/affiliate/creatives', 'icon' => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>', 'label' => 'Creatives Library', 'match' => '/affiliate/creatives', 'keywords' => 'banners ads'],
            ['href' => '/affiliate/shortener', 'icon' => '<path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>', 'label' => 'URL Shortener', 'match' => '/affiliate/shortener', 'keywords' => 'short link'],
        ]],
        ['key' => 'aff_traffic', 'label' => 'Traffic & Logs', 'accent' => '#06b6d4', 'icon' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>', 'items' => [
            ['href' => '/affiliate/conversions', 'icon' => '<polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/>', 'label' => 'Conversions', 'match' => '/affiliate/conversions', 'keywords' => 'leads sales'],
            ['href' => '/affiliate/clicks', 'icon' => '<path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7"/>', 'label' => 'Clicks Log', 'match' => '/affiliate/clicks', 'keywords' => 'traffic visits'],
        ]],
        ['key' => 'aff_integrations', 'label' => 'Tracking Integrations', 'accent' => '#0ea5e9', 'icon' => '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>', 'items' => [
            ['href' => '/affiliate/postbacks', 'icon' => '<path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/>', 'label' => 'Postbacks', 'match' => '/affiliate/postbacks', 'keywords' => 's2s tracker'],
            ['href' => '/affiliate/ad-pixels', 'icon' => '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/>', 'label' => 'Ad S2S Pixels', 'match' => '/affiliate/ad-pixels', 'keywords' => 'facebook tiktok google'],
            ['href' => '/affiliate/api', 'icon' => '<path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/>', 'label' => 'API Access', 'match' => '/affiliate/api', 'keywords' => 'api key developer'],
        ]],
        ['key' => 'aff_billing', 'label' => 'Billing & Payouts', 'accent' => '#22c55e', 'icon' => '<line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/>', 'items' => [
            ['href' => '/affiliate/payments', 'icon' => '<rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/>', 'label' => 'Payments', 'match' => '/affiliate/payments', 'keywords' => 'withdraw balance'],
            ['href' => '/affiliate/kyc', 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/>', 'label' => 'KYC Verification', 'badge' => $kycBadge, 'match' => '/affiliate/kyc', 'keywords' => 'kyc nid passport driving license verification tax payout'],
            ['href' => '/affiliate/invoices', 'icon' => '<rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/><line x1="9" y1="15" x2="13" y2="15"/>', 'label' => 'Invoices', 'match' => '/affiliate/invoice', 'keywords' => 'receipts'],
            ['href' => '/affiliate/transactions', 'icon' => '<polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/>', 'label' => 'Transactions', 'match' => '/affiliate/transactions', 'keywords' => 'ledger history'],
            ['href' => '/affiliate/referrals', 'icon' => '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/>', 'label' => 'Referrals', 'match' => '/affiliate/referrals', 'keywords' => 'invite commission'],
        ]],
        ['key' => 'aff_account', 'label' => 'Account & Support', 'accent' => '#8b5cf6', 'icon' => '<path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/>', 'items' => [
            ['href' => '/affiliate/my-manager', 'icon' => '<path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/>', 'label' => 'Affiliate Manager', 'match' => '/affiliate/my-manager', 'keywords' => 'contact telegram skype help'],
            ['href' => '/affiliate/profile', 'icon' => '<path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/>', 'label' => 'Profile', 'match' => '/affiliate/profile', 'keywords' => 'settings password email'],
            ['href' => '/affiliate/security', 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>', 'label' => 'Security (2FA)', 'match' => '/affiliate/security', 'keywords' => 'authenticator'],
        ]],
    ];
}

function advertiserNav(array $user): array {
    return [
        ['key' => 'adv_overview', 'label' => 'Overview & Reports', 'accent' => '#3b82f6', 'icon' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>', 'items' => [
            ['href' => '/advertiser', 'exact' => true, 'icon' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/>', 'label' => 'Dashboard'],
            ['href' => '/advertiser/reports', 'icon' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>', 'label' => 'Reports', 'match' => '/advertiser/reports'],
        ]],
        ['key' => 'adv_campaigns', 'label' => 'Offers & Conversions', 'accent' => '#10b981', 'icon' => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 01-2.83 0L2 12V2h10l8.59 8.59a2 2 0 010 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>', 'items' => [
            ['href' => '/advertiser/offers', 'icon' => '<path d="M20 7H4a2 2 0 00-2 2v10a2 2 0 002 2h16a2 2 0 002-2V9a2 2 0 00-2-2z"/>', 'label' => 'My Offers', 'match' => '/advertiser/offers'],
            ['href' => '/advertiser/creatives', 'icon' => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>', 'label' => 'Creatives', 'match' => '/advertiser/creatives'],
            ['href' => '/advertiser/promo-codes', 'icon' => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 01-2.83 0L2 12V2h10l8.59 8.59a2 2 0 010 2.82z"/>', 'label' => 'Promo Codes', 'match' => '/advertiser/promo-codes'],
            ['href' => '/advertiser/conversions', 'icon' => '<polyline points="9 11 12 14 22 4"/>', 'label' => 'Conversions', 'match' => '/advertiser/conversions'],
        ]],
        ['key' => 'adv_finance', 'label' => 'Billing & Finance', 'accent' => '#22c55e', 'icon' => '<rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/>', 'items' => [
            ['href' => '/advertiser/wallet', 'icon' => '<rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/>', 'label' => 'Prepaid Wallet', 'match' => '/advertiser/wallet'],
            ['href' => '/advertiser/invoices', 'icon' => '<rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/>', 'label' => 'Invoices', 'match' => '/advertiser/invoices'],
        ]],
        ['key' => 'adv_account', 'label' => 'Account & Security', 'accent' => '#6366f1', 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>', 'items' => [
            ['href' => '/advertiser/profile', 'icon' => '<path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/>', 'label' => 'Profile', 'match' => '/advertiser/profile'],
            ['href' => '/advertiser/security', 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>', 'label' => 'Security (2FA)', 'match' => '/advertiser/security'],
            ['href' => '/advertiser/api', 'icon' => '<path d="M12 2L2 7l10 5 10-5-10-5z"/>', 'label' => 'API Access', 'match' => '/advertiser/api'],
        ]],
    ];
}

function managerNav(array $user): array {
    $canViewAffs  = managerHasPerm($user, 'view_affiliates');
    $canViewConvs = managerHasPerm($user, 'view_conversions');

    $affItems = [];
    if ($canViewAffs) {
        $affItems[] = ['href' => '/manager/affiliates', 'icon' => '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/>', 'label' => 'Affiliates', 'match' => '/manager/affiliates', 'keywords' => 'publishers team'];
    }
    $affItems[] = ['href' => '/manager/commissions', 'icon' => '<path d="M12 2v20M17 5H9.5a3.5 3.5 0 100 7h5a3.5 3.5 0 110 7H6"/>', 'label' => 'Commissions', 'match' => '/manager/commissions', 'keywords' => 'earnings'];
    $affItems[] = ['href' => '/manager/disputes', 'icon' => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>', 'label' => 'Conversion Disputes', 'match' => '/manager/disputes', 'keywords' => 'reject review'];
    $affItems[] = ['href' => '/manager/email-changes', 'icon' => '<path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/>', 'label' => 'Email Changes', 'match' => '/manager/email-changes', 'keywords' => 'requests'];

    $trackingItems = [
        ['href' => '/manager/postbacks', 'icon' => '<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>', 'label' => 'Affiliate Postbacks', 'match' => '/manager/postbacks', 'keywords' => 's2s logs'],
        ['href' => '/manager/tracking-debugger', 'icon' => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>', 'label' => 'Tracking Debugger', 'match' => '/manager/tracking-debugger', 'keywords' => 'click trace'],
    ];
    if ($canViewConvs) {
        $trackingItems[] = ['href' => '/manager/fraud', 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>', 'label' => 'Fraud Monitoring', 'match' => '/manager/fraud', 'keywords' => 'vpn proxy bot alerts'];
    }
    $trackingItems[] = ['href' => '/manager/audit-logs', 'icon' => '<path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/>', 'label' => 'Audit Activity', 'match' => '/manager/audit-logs', 'keywords' => 'history'];

    return [
        ['key' => 'mgr_overview', 'label' => 'Overview & Reports', 'accent' => '#3b82f6', 'icon' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>', 'items' => [
            ['href' => '/manager', 'exact' => true, 'icon' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/>', 'label' => 'Dashboard'],
            ['href' => '/manager/reports', 'icon' => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>', 'label' => 'Reports', 'match' => '/manager/reports'],
            ['href' => '/manager/pivot-reports', 'icon' => '<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="21" x2="9" y2="9"/>', 'label' => 'Pivot Reports', 'match' => '/manager/pivot-reports'],
        ]],
        ['key' => 'mgr_offers', 'label' => 'Offers & Links', 'accent' => '#10b981', 'icon' => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 01-2.83 0L2 12V2h10l8.59 8.59a2 2 0 010 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>', 'items' => [
            ['href' => '/manager/offers', 'icon' => '<rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/><line x1="9" y1="15" x2="13" y2="15"/>', 'label' => 'Browse Offers', 'match' => '/manager/offers'],
            ['href' => '/manager/campaigns', 'icon' => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>', 'label' => 'Affiliate Links', 'match' => '/manager/campaigns'],
            ['href' => '/manager/smartlinks', 'icon' => '<path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/>', 'label' => 'Smartlinks', 'match' => '/manager/smartlinks'],
        ]],
        ['key' => 'mgr_affiliates', 'label' => 'My Affiliates', 'accent' => '#8b5cf6', 'icon' => '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/>', 'items' => $affItems],
        ['key' => 'mgr_tracking', 'label' => 'Tracking & Fraud', 'accent' => '#ef4444', 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>', 'items' => $trackingItems],
        ['key' => 'mgr_finance', 'label' => 'Finance', 'accent' => '#22c55e', 'icon' => '<line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/>', 'items' => [
            ['href' => '/manager/payments', 'icon' => '<rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/>', 'label' => 'My Payments', 'match' => '/manager/payments'],
            ['href' => '/manager/invoices', 'icon' => '<rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/><line x1="9" y1="15" x2="13" y2="15"/>', 'label' => 'Invoices', 'match' => '/manager/invoice'],
        ]],
        ['key' => 'mgr_account', 'label' => 'Account & Support', 'accent' => '#6366f1', 'icon' => '<path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/>', 'items' => [
            ['href' => '/manager/chat', 'icon' => '<path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/>', 'label' => 'Support Chat', 'match' => '/manager/chat'],
            ['href' => '/manager/profile', 'icon' => '<path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/>', 'label' => 'Profile', 'match' => '/manager/profile'],
            ['href' => '/manager/security', 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>', 'label' => 'Security (2FA)', 'match' => '/manager/security'],
        ]],
    ];
}
