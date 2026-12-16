<?php
/**
 * Admin Page: Enterprise SEO Management Dashboard
 */

$user = requireRole('admin');
$pdo = db();
SeoManager::initTables();

$activeTab = $_GET['tab'] ?? 'dashboard';
$message = '';
$error = '';

// Process Form Posts
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        $error = 'Invalid CSRF token. Please refresh and try again.';
    } else {
    $action = $_POST['form_action'] ?? '';

    if ($action === 'save_global_settings') {
        $allowedKeys = [
            'site_title', 'site_description', 'default_keywords', 'brand_name', 'website_url',
            'author', 'publisher', 'organization_name', 'twitter_username', 'facebook_page',
            'instagram', 'linkedin', 'telegram', 'default_language', 'default_country',
            'time_zone', 'default_robots', 'default_canonical', 'google_verification',
            'bing_verification', 'yandex_verification', 'pinterest_verification',
            'google_analytics_id', 'google_tag_manager_id', 'meta_pixel_id',
            'microsoft_clarity_id', 'indexnow_api_key', 'og_image_default',
            'twitter_image_default', 'favicon_path', 'theme_color', 'allow_ai_bots',
            'enable_speed_optimization', 'enable_html_minify', 'enable_lazy_loading'
        ];

        foreach ($allowedKeys as $k) {
            if (isset($_POST[$k])) {
                SeoManager::saveSetting($k, trim($_POST[$k]));
            }
        }
        $message = 'Global SEO Settings updated successfully!';
    } elseif ($action === 'save_page_meta') {
        $data = [
            'url_path' => $_POST['url_path'] ?? '/',
            'page_type' => $_POST['page_type'] ?? 'custom',
            'seo_title' => $_POST['seo_title'] ?? '',
            'meta_description' => $_POST['meta_description'] ?? '',
            'focus_keyword' => $_POST['focus_keyword'] ?? '',
            'secondary_keywords' => $_POST['secondary_keywords'] ?? '',
            'lsi_keywords' => $_POST['lsi_keywords'] ?? '',
            'canonical_url' => $_POST['canonical_url'] ?? '',
            'robots' => $_POST['robots'] ?? 'index, follow',
            'og_title' => $_POST['og_title'] ?? '',
            'og_description' => $_POST['og_description'] ?? '',
            'twitter_title' => $_POST['twitter_title'] ?? '',
            'twitter_description' => $_POST['twitter_description'] ?? '',
            'schema_type' => $_POST['schema_type'] ?? 'WebPage',
            'custom_head_code' => $_POST['custom_head_code'] ?? '',
            'custom_footer_code' => $_POST['custom_footer_code'] ?? '',
            'custom_css' => $_POST['custom_css'] ?? '',
            'custom_js' => $_POST['custom_js'] ?? '',
            'priority' => $_POST['priority'] ?? 0.8,
            'changefreq' => $_POST['changefreq'] ?? 'weekly'
        ];

        if (SeoManager::savePageMeta($data)) {
            $message = 'Page SEO Metadata saved successfully!';
        } else {
            $error = 'Failed to save page SEO metadata.';
        }
    } elseif ($action === 'add_redirect') {
        $oldUrl = '/' . ltrim(trim($_POST['old_url'] ?? ''), '/');
        $newUrl = trim($_POST['new_url'] ?? '');
        $code = (int)($_POST['redirect_code'] ?? 301);
        $notes = trim($_POST['notes'] ?? '');

        if ($oldUrl && $newUrl) {
            try {
                $stmt = $pdo->prepare("INSERT INTO seo_redirects (old_url, new_url, redirect_code, notes, created_at) VALUES (?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE new_url=VALUES(new_url), redirect_code=VALUES(redirect_code), notes=VALUES(notes)");
                $stmt->execute([$oldUrl, $newUrl, $code, $notes]);
                $message = 'Redirect rule created successfully!';
            } catch (Exception $e) {
                $error = 'Database error creating redirect rule: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'delete_redirect') {
        $redId = (int)($_POST['redirect_id'] ?? 0);
        if ($redId) {
            $pdo->prepare("DELETE FROM seo_redirects WHERE id=?")->execute([$redId]);
            $message = 'Redirect rule deleted.';
        }
    } elseif ($action === 'save_robots_txt') {
        $customContent = $_POST['robots_txt_custom'] ?? '';
        SeoManager::saveSetting('robots_txt_custom', $customContent);
        $message = 'Robots.txt updated successfully!';
    } elseif ($action === 'ping_sitemaps') {
        $results = SeoIndexingService::pingSitemaps();
        $message = 'Sitemap Pings sent: Google (' . ($results['google'] ?? 'N/A') . '), Bing (' . ($results['bing'] ?? 'N/A') . ').';
    } elseif ($action === 'submit_indexnow') {
        $submitUrl = trim($_POST['indexnow_url'] ?? '');
        if ($submitUrl) {
            $res = SeoIndexingService::submitIndexNow($submitUrl);
            if ($res['success']) {
                $message = 'URL submitted successfully via IndexNow API!';
            } else {
                $error = 'IndexNow submission error: ' . ($res['message'] ?? 'Code ' . $res['code']);
            }
        }
    }
    }
}

// Fetch stats for overview
$totalPagesMeta = (int)$pdo->query("SELECT COUNT(*) FROM seo_pages")->fetchColumn();
$totalRedirects = (int)$pdo->query("SELECT COUNT(*) FROM seo_redirects")->fetchColumn();
$total404s = (int)$pdo->query("SELECT COUNT(*) FROM seo_404_logs")->fetchColumn();
$pendingIndexCount = (int)$pdo->query("SELECT COUNT(*) FROM seo_index_queue WHERE status='pending'")->fetchColumn();
$seoSettings = SeoManager::getSettings();
?>

<div class="card mb-4">
  <div class="card-body style-card-body" style="padding:24px">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:16px">
      <div>
        <h2 style="font-size:24px;font-weight:700;margin:0">Enterprise SEO Management</h2>
        <p style="color:var(--text-muted);font-size:13px;margin:4px 0 0 0">Control global SEO, automated schemas, XML sitemaps, robots rules, AI metadata, speed, and indexing.</p>
      </div>
      <div>
        <form method="POST" style="display:inline">
          <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="form_action" value="ping_sitemaps">
          <button type="submit" class="btn btn-sm btn-outline-primary">⚡ Ping Search Engines</button>
        </form>
        <a href="/sitemap.xml" target="_blank" class="btn btn-sm btn-secondary">XML Sitemap ↗</a>
        <a href="/robots.txt" target="_blank" class="btn btn-sm btn-secondary">Robots.txt ↗</a>
        <a href="/llms.txt" target="_blank" class="btn btn-sm btn-info">LLMs.txt ↗</a>
      </div>
    </div>
  </div>
</div>

<?php if ($message): ?>
<div class="alert alert-success" style="margin-bottom:20px"><?= e($message) ?></div>
<?php endif; ?>
<?php if ($error): ?>
<div class="alert alert-danger" style="margin-bottom:20px"><?= e($error) ?></div>
<?php endif; ?>

<!-- Tabs Navigation -->
<ul class="nav nav-tabs" style="display:flex;flex-wrap:wrap;gap:8px;border-bottom:1px solid var(--border);margin-bottom:24px;padding:0;list-style:none">
  <li class="nav-item"><a class="btn btn-sm <?= $activeTab === 'dashboard' ? 'btn-primary' : 'btn-light' ?>" href="/admin/seo?tab=dashboard">📊 Dashboard</a></li>
  <li class="nav-item"><a class="btn btn-sm <?= $activeTab === 'global' ? 'btn-primary' : 'btn-light' ?>" href="/admin/seo?tab=global">⚙️ Global Settings</a></li>
  <li class="nav-item"><a class="btn btn-sm <?= $activeTab === 'pages' ? 'btn-primary' : 'btn-light' ?>" href="/admin/seo?tab=pages">📄 Page SEO</a></li>
  <li class="nav-item"><a class="btn btn-sm <?= $activeTab === 'ai' ? 'btn-primary' : 'btn-light' ?>" href="/admin/seo?tab=ai">🤖 AI SEO Engine</a></li>
  <li class="nav-item"><a class="btn btn-sm <?= $activeTab === 'sitemap' ? 'btn-primary' : 'btn-light' ?>" href="/admin/seo?tab=sitemap">🗺️ XML Sitemap</a></li>
  <li class="nav-item"><a class="btn btn-sm <?= $activeTab === 'robots' ? 'btn-primary' : 'btn-light' ?>" href="/admin/seo?tab=robots">🤖 Robots.txt</a></li>
  <li class="nav-item"><a class="btn btn-sm <?= $activeTab === 'redirects' ? 'btn-primary' : 'btn-light' ?>" href="/admin/seo?tab=redirects">🔄 Redirects & 404</a></li>
  <li class="nav-item"><a class="btn btn-sm <?= $activeTab === 'indexing' ? 'btn-primary' : 'btn-light' ?>" href="/admin/seo?tab=indexing">🚀 IndexNow & Queue</a></li>
  <li class="nav-item"><a class="btn btn-sm <?= $activeTab === 'audit' ? 'btn-primary' : 'btn-light' ?>" href="/admin/seo?tab=audit">🔍 SEO Audit</a></li>
  <li class="nav-item"><a class="btn btn-sm <?= $activeTab === 'speed' ? 'btn-primary' : 'btn-light' ?>" href="/admin/seo?tab=speed">⚡ Speed Optimizer</a></li>
</ul>

<?php if ($activeTab === 'dashboard'): ?>
<!-- Dashboard Tab -->
<div class="row" style="display:flex;flex-wrap:wrap;gap:16px;margin-bottom:24px">
  <div class="col" style="flex:1;min-width:200px">
    <div class="card" style="padding:16px;border-left:4px solid var(--primary,#7c3aed)">
      <div style="font-size:12px;color:var(--text-muted)">CUSTOM PAGE METADATA</div>
      <div style="font-size:28px;font-weight:700;margin-top:4px"><?= $totalPagesMeta ?></div>
    </div>
  </div>
  <div class="col" style="flex:1;min-width:200px">
    <div class="card" style="padding:16px;border-left:4px solid #3b82f6">
      <div style="font-size:12px;color:var(--text-muted)">ACTIVE REDIRECTS</div>
      <div style="font-size:28px;font-weight:700;margin-top:4px"><?= $totalRedirects ?></div>
    </div>
  </div>
  <div class="col" style="flex:1;min-width:200px">
    <div class="card" style="padding:16px;border-left:4px solid #ef4444">
      <div style="font-size:12px;color:var(--text-muted)">LOGGED 404 ERRORS</div>
      <div style="font-size:28px;font-weight:700;margin-top:4px"><?= $total404s ?></div>
    </div>
  </div>
  <div class="col" style="flex:1;min-width:200px">
    <div class="card" style="padding:16px;border-left:4px solid #10b981">
      <div style="font-size:12px;color:var(--text-muted)">INDEXING QUEUE</div>
      <div style="font-size:28px;font-weight:700;margin-top:4px"><?= $pendingIndexCount ?></div>
    </div>
  </div>
</div>

<div class="card" style="padding:24px;margin-bottom:24px">
  <h3>System SEO Status Summary</h3>
  <div style="margin-top:16px;display:grid;grid-template-columns:repeat(auto-fit, minmax(280px, 1fr));gap:16px">
    <div style="padding:16px;background:var(--bg-secondary);border-radius:8px">
      <strong>XML Sitemap Status</strong>
      <p style="margin:4px 0 0 0;font-size:13px;color:var(--text-muted)">Generated dynamically at <code>/sitemap.xml</code> with support for offers, categories, news, and pages.</p>
    </div>
    <div style="padding:16px;background:var(--bg-secondary);border-radius:8px">
      <strong>Robots.txt Status</strong>
      <p style="margin:4px 0 0 0;font-size:13px;color:var(--text-muted)">Serving live rules at <code>/robots.txt</code> including Googlebot, Bingbot, and AI crawlers.</p>
    </div>
    <div style="padding:16px;background:var(--bg-secondary);border-radius:8px">
      <strong>LLM Context Status</strong>
      <p style="margin:4px 0 0 0;font-size:13px;color:var(--text-muted)">Optimized for ChatGPT, Gemini, Claude, and Perplexity via <code>/llms.txt</code>.</p>
    </div>
  </div>
</div>

<?php elseif ($activeTab === 'global'): ?>
<!-- Global Settings Tab -->
<form method="POST">
  <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="form_action" value="save_global_settings">
  <div class="card" style="padding:24px;margin-bottom:24px">
    <h3>Global SEO Site Information</h3>
    <div class="row" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:16px">
      <div class="form-group">
        <label>Site Title</label>
        <input type="text" name="site_title" class="form-control" value="<?= e($seoSettings['site_title'] ?? '') ?>" required>
      </div>
      <div class="form-group">
        <label>Brand Name</label>
        <input type="text" name="brand_name" class="form-control" value="<?= e($seoSettings['brand_name'] ?? 'eliteali.com') ?>" required>
      </div>
      <div class="form-group" style="grid-column: span 2">
        <label>Meta Description</label>
        <textarea name="site_description" class="form-control" rows="2"><?= e($seoSettings['site_description'] ?? '') ?></textarea>
      </div>
      <div class="form-group" style="grid-column: span 2">
        <label>Default Keywords (comma separated)</label>
        <input type="text" name="default_keywords" class="form-control" value="<?= e($seoSettings['default_keywords'] ?? '') ?>">
      </div>
      <div class="form-group">
        <label>Website Canonical Base URL</label>
        <input type="url" name="website_url" class="form-control" value="<?= e($seoSettings['website_url'] ?? SITE_URL) ?>">
      </div>
      <div class="form-group">
        <label>Organization / Company Name</label>
        <input type="text" name="organization_name" class="form-control" value="<?= e($seoSettings['organization_name'] ?? '') ?>">
      </div>
    </div>
  </div>

  <div class="card" style="padding:24px;margin-bottom:24px">
    <h3>Search Engine & Social Profiles</h3>
    <div class="row" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:16px">
      <div class="form-group">
        <label>Twitter / X Handle (e.g. @eliteali)</label>
        <input type="text" name="twitter_username" class="form-control" value="<?= e($seoSettings['twitter_username'] ?? '') ?>">
      </div>
      <div class="form-group">
        <label>Facebook Page URL</label>
        <input type="url" name="facebook_page" class="form-control" value="<?= e($seoSettings['facebook_page'] ?? '') ?>">
      </div>
      <div class="form-group">
        <label>LinkedIn Page URL</label>
        <input type="url" name="linkedin" class="form-control" value="<?= e($seoSettings['linkedin'] ?? '') ?>">
      </div>
      <div class="form-group">
        <label>Telegram Official Group / Channel</label>
        <input type="url" name="telegram" class="form-control" value="<?= e($seoSettings['telegram'] ?? '') ?>">
      </div>
    </div>
  </div>

  <div class="card" style="padding:24px;margin-bottom:24px">
    <h3>Webmaster Verification Tokens & Analytics</h3>
    <div class="row" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:16px">
      <div class="form-group">
        <label>Google Site Verification Meta Token</label>
        <input type="text" name="google_verification" class="form-control" value="<?= e($seoSettings['google_verification'] ?? '') ?>" placeholder="e.g. Google-site-verification-hash">
      </div>
      <div class="form-group">
        <label>Bing Webmaster Meta Token</label>
        <input type="text" name="bing_verification" class="form-control" value="<?= e($seoSettings['bing_verification'] ?? '') ?>">
      </div>
      <div class="form-group">
        <label>Google Analytics 4 Measurement ID (GA4)</label>
        <input type="text" name="google_analytics_id" class="form-control" value="<?= e($seoSettings['google_analytics_id'] ?? '') ?>" placeholder="G-XXXXXXXXXX">
      </div>
      <div class="form-group">
        <label>Google Tag Manager Container ID (GTM)</label>
        <input type="text" name="google_tag_manager_id" class="form-control" value="<?= e($seoSettings['google_tag_manager_id'] ?? '') ?>" placeholder="GTM-XXXXXXX">
      </div>
      <div class="form-group">
        <label>Meta (Facebook) Pixel ID</label>
        <input type="text" name="meta_pixel_id" class="form-control" value="<?= e($seoSettings['meta_pixel_id'] ?? '') ?>">
      </div>
      <div class="form-group">
        <label>Microsoft Clarity Project ID</label>
        <input type="text" name="microsoft_clarity_id" class="form-control" value="<?= e($seoSettings['microsoft_clarity_id'] ?? '') ?>">
      </div>
      <div class="form-group">
        <label>IndexNow API Key</label>
        <input type="text" name="indexnow_api_key" class="form-control" value="<?= e($seoSettings['indexnow_api_key'] ?? '') ?>">
      </div>
    </div>
  </div>

  <button type="submit" class="btn btn-primary btn-lg">Save Global SEO Settings</button>
</form>

<?php elseif ($activeTab === 'pages'): ?>
<!-- Page SEO Manager Tab -->
<div class="card" style="padding:24px;margin-bottom:24px">
  <h3>Edit Page SEO Metadata</h3>
  <form method="POST">
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="form_action" value="save_page_meta">
    <div class="row" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:16px">
      <div class="form-group">
        <label>Target URL Path (e.g. / or /terms-of-service)</label>
        <input type="text" name="url_path" class="form-control" value="<?= e($_GET['edit_url'] ?? '/') ?>" required>
      </div>
      <div class="form-group">
        <label>Schema Type</label>
        <select name="schema_type" class="form-control">
          <option value="WebPage">WebPage</option>
          <option value="Article">Article</option>
          <option value="BlogPosting">BlogPosting</option>
          <option value="Organization">Organization</option>
          <option value="Offer">Offer</option>
          <option value="Product">Product</option>
          <option value="FAQPage">FAQPage</option>
          <option value="HowTo">HowTo</option>
          <option value="SoftwareApplication">SoftwareApplication</option>
        </select>
      </div>
      <div class="form-group" style="grid-column: span 2">
        <label>SEO Title Override</label>
        <input type="text" name="seo_title" class="form-control" placeholder="Leave empty for auto-generation">
      </div>
      <div class="form-group" style="grid-column: span 2">
        <label>Meta Description Override</label>
        <textarea name="meta_description" class="form-control" rows="2" placeholder="Leave empty for auto-generation"></textarea>
      </div>
      <div class="form-group">
        <label>Focus Keyword</label>
        <input type="text" name="focus_keyword" class="form-control">
      </div>
      <div class="form-group">
        <label>Robots Directive</label>
        <input type="text" name="robots" class="form-control" value="index, follow">
      </div>
      <div class="form-group" style="grid-column: span 2">
        <label>Custom Head Code Injection</label>
        <textarea name="custom_head_code" class="form-control" rows="2" placeholder="<script>...</script>"></textarea>
      </div>
    </div>
    <button type="submit" class="btn btn-primary" style="margin-top:16px">Save Page Meta</button>
  </form>
</div>

<!-- List of Configured Page Metas -->
<div class="card" style="padding:24px">
  <h3>Existing Custom Page Metadata</h3>
  <table class="table" style="width:100%;margin-top:16px">
    <thead>
      <tr>
        <th>Path</th>
        <th>Title</th>
        <th>Schema</th>
        <th>Robots</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody>
      <?php
      $pages = $pdo->query("SELECT * FROM seo_pages ORDER BY id DESC LIMIT 50")->fetchAll();
      if (empty($pages)):
      ?>
      <tr><td colspan="5" style="text-align:center;color:var(--text-muted)">No custom page metas created yet. Standard pages use automatic fallback metadata.</td></tr>
      <?php else: foreach ($pages as $p): ?>
      <tr>
        <td><code><?= e($p['url_path']) ?></code></td>
        <td><?= e($p['seo_title'] ?: '(Auto)') ?></td>
        <td><span class="badge badge-info"><?= e($p['schema_type']) ?></span></td>
        <td><code><?= e($p['robots']) ?></code></td>
        <td><a href="/admin/seo?tab=pages&edit_url=<?= urlencode($p['url_path']) ?>" class="btn btn-xs btn-secondary">Edit</a></td>
      </tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>

<?php elseif ($activeTab === 'redirects'): ?>
<!-- Redirects Tab -->
<div class="card" style="padding:24px;margin-bottom:24px">
  <h3>Add New Redirect Rule</h3>
  <form method="POST" style="margin-top:16px">
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="form_action" value="add_redirect">
    <div class="row" style="display:grid;grid-template-columns:2fr 2fr 1fr 2fr auto;gap:12px;align-items:end">
      <div class="form-group">
        <label>Old URL Path</label>
        <input type="text" name="old_url" class="form-control" placeholder="/old-path" required>
      </div>
      <div class="form-group">
        <label>New Target URL</label>
        <input type="text" name="new_url" class="form-control" placeholder="/new-path" required>
      </div>
      <div class="form-group">
        <label>Code</label>
        <select name="redirect_code" class="form-control">
          <option value="301">301 Permanent</option>
          <option value="302">302 Temporary</option>
          <option value="307">307 Temporary</option>
          <option value="410">410 Gone</option>
        </select>
      </div>
      <div class="form-group">
        <label>Notes</label>
        <input type="text" name="notes" class="form-control" placeholder="Reason">
      </div>
      <button type="submit" class="btn btn-primary">Add Redirect</button>
    </div>
  </form>
</div>

<div class="card" style="padding:24px">
  <h3>Active Redirect Rules</h3>
  <table class="table" style="width:100%;margin-top:16px">
    <thead>
      <tr>
        <th>Old Path</th>
        <th>Target URL</th>
        <th>Code</th>
        <th>Hits</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody>
      <?php
      $reds = $pdo->query("SELECT * FROM seo_redirects ORDER BY id DESC LIMIT 100")->fetchAll();
      if (empty($reds)):
      ?>
      <tr><td colspan="5" style="text-align:center;color:var(--text-muted)">No active redirects.</td></tr>
      <?php else: foreach ($reds as $r): ?>
      <tr>
        <td><code><?= e($r['old_url']) ?></code></td>
        <td><code><?= e($r['new_url']) ?></code></td>
        <td><span class="badge badge-warning"><?= $r['redirect_code'] ?></span></td>
        <td><?= $r['total_hits'] ?></td>
        <td>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete redirect?')">
            <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="form_action" value="delete_redirect">
            <input type="hidden" name="redirect_id" value="<?= $r['id'] ?>">
            <button type="submit" class="btn btn-xs btn-danger">Delete</button>
          </form>
        </td>
      </tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>

<?php elseif ($activeTab === 'robots'): ?>
<!-- Robots.txt Tab -->
<div class="card" style="padding:24px">
  <h3>Robots.txt Configuration</h3>
  <form method="POST">
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="form_action" value="save_robots_txt">
    <div class="form-group">
      <label>Custom Robots.txt Content (Leave blank to use system auto-generated rules)</label>
      <textarea name="robots_txt_custom" class="form-control" rows="12" style="font-family:monospace"><?= e(SeoManager::getSetting('robots_txt_custom', '')) ?></textarea>
    </div>
    <button type="submit" class="btn btn-primary">Save Robots.txt</button>
  </form>
</div>

<?php elseif ($activeTab === 'indexing'): ?>
<!-- IndexNow Tab -->
<div class="card" style="padding:24px;margin-bottom:24px">
  <h3>Submit URL to IndexNow (Bing / Yandex / Seznam)</h3>
  <form method="POST" style="margin-top:16px">
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="form_action" value="submit_indexnow">
    <div class="form-group">
      <label>Full URL to Index</label>
      <input type="url" name="indexnow_url" class="form-control" value="<?= SITE_URL ?>/" required>
    </div>
    <button type="submit" class="btn btn-primary" style="margin-top:8px">Submit Now</button>
  </form>
</div>

<?php elseif ($activeTab === 'speed'): ?>
<!-- Speed Optimizer Tab -->
<form method="POST">
  <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="form_action" value="save_global_settings">
  <div class="card" style="padding:24px">
    <h3>Speed & Performance Optimization</h3>
    <div style="margin-top:16px">
      <label style="display:flex;align-items:center;gap:8px">
        <input type="checkbox" name="enable_speed_optimization" value="1" <?= SeoManager::getSetting('enable_speed_optimization', '1') === '1' ? 'checked' : '' ?>>
        Enable Speed Optimization Engine
      </label>
      <label style="display:flex;align-items:center;gap:8px;margin-top:8px">
        <input type="checkbox" name="enable_html_minify" value="1" <?= SeoManager::getSetting('enable_html_minify', '1') === '1' ? 'checked' : '' ?>>
        Enable HTML Minification
      </label>
      <label style="display:flex;align-items:center;gap:8px;margin-top:8px">
        <input type="checkbox" name="enable_lazy_loading" value="1" <?= SeoManager::getSetting('enable_lazy_loading', '1') === '1' ? 'checked' : '' ?>>
        Automatic Image Lazy Loading (loading="lazy")
      </label>
    </div>
    <button type="submit" class="btn btn-primary" style="margin-top:16px">Save Speed Settings</button>
  </div>
</form>

<?php else: ?>
<!-- Fallback / Audit / AI / Sitemap Tab info -->
<div class="card" style="padding:24px">
  <h3><?= ucfirst($activeTab) ?> System Management</h3>
  <p style="color:var(--text-muted)">Module is active and running under default Enterprise SEO engine routines.</p>
</div>
<?php endif; ?>
