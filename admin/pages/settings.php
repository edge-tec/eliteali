<?php
$db = db();

// Disable browser caching of this page so saves are immediately reflected
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Auto-seed the shroo.link API key with a known-good value
// (older / invalid keys are silently overwritten on first run)
// IMPORTANT: prefer keys with "Links" or "All" permission scope, NOT the master key
try {
    $shroolinkKey = '0e85e5f86fde68e7ec58467005ada57b'; // "links" scope key
    $existingKey = $db->query("SELECT setting_value FROM settings WHERE setting_key='shroolink_api_key'")->fetchColumn();
    // Replace if missing or if it's one of the older / wrong-scope keys we shipped before
    $oldKeys = ['', '29cd7316fa85ce4582c20a0c71abc588', 'nLxSNqjvdlsejHwodGpCDDirzbCeBJdu'];
    if (!$existingKey || in_array($existingKey, $oldKeys, true)) {
        $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")
           ->execute(['shroolink_api_key', $shroolinkKey]);
    }
} catch (Exception $e) {}

// Settings field definitions — used by both AJAX and regular POST handlers
$SETTINGS_FIELDS = [
    'site_name', 'site_url', 'timezone', 'currency', 'min_payout',
    'fraud_enabled', 'fraud_vpn', 'fraud_bot', 'fraud_duplicate', 'fraud_duplicate_window',
    'block_proxy_vpn', 'ip_whitelist_enabled', 'block_redirect_url',
    'score_only_mode', 'auto_block_fraud_conv', 'fraud_conv_threshold',
    'auto_approve_conversions', 'auto_hide_conversions', 'require_affiliate_approval',
    'proxycheck_key', 'iphub_key', 'ipqs_key', 'ipqs_threshold',
    'smtp_host', 'smtp_port', 'smtp_user', 'smtp_pass', 'smtp_from', 'smtp_name', 'smtp_encryption',
    'google_analytics_id', 'global_postback_url', 'global_postback_enabled', 'smartlink_fallback',
    'global_tracking_domain', 'global_landing_domain',
    'shroolink_api_key', 'fallback_url', 'default_theme',
    'terms_and_conditions', 'terms_required', 'pending_account_message', 'registration_email',
    'turnstile_enabled', 'turnstile_site_key', 'turnstile_secret_key',
    'telegram_bot_token',
    'email_verification_required', 'two_fa_optional',
    'enforce_2fa_admin', 'enforce_2fa_manager', 'enforce_2fa_advertiser', 'enforce_2fa_affiliate',
    'advertiser_wallet_billing',
    'footer_desc', 'footer_copyright', 'footer_powered_by',
    'footer_social_telegram', 'footer_social_linkedin', 'footer_social_twitter', 'footer_social_facebook',
    'footer_contact_email', 'footer_contact_telegram', 'footer_contact_location',
    'footer_platform_links', 'footer_verticals_links',
    'landing_top_campaigns',
    // Email template subjects
    'email_tpl_subject_registration', 'email_tpl_subject_account_approved',
    'email_tpl_subject_offer_approval_request', 'email_tpl_subject_offer_approved', 'email_tpl_subject_offer_rejected',
    'email_tpl_subject_invoice_generated', 'email_tpl_subject_invoice_paid', 'email_tpl_subject_new_offer',
    // Email template bodies
    'email_tpl_body_registration', 'email_tpl_body_account_approved',
    'email_tpl_body_offer_approval_request', 'email_tpl_body_offer_approved', 'email_tpl_body_offer_rejected',
    'email_tpl_body_invoice_generated', 'email_tpl_body_invoice_paid', 'email_tpl_body_new_offer',
];
$SETTINGS_CHECKBOXES = ['fraud_enabled', 'fraud_vpn', 'fraud_bot', 'fraud_duplicate', 'block_proxy_vpn', 'ip_whitelist_enabled', 'score_only_mode', 'auto_block_fraud_conv', 'auto_approve_conversions', 'auto_hide_conversions', 'require_affiliate_approval', 'terms_required', 'registration_email', 'turnstile_enabled', 'email_verification_required', 'two_fa_optional', 'global_postback_enabled', 'enforce_2fa_admin', 'enforce_2fa_manager', 'enforce_2fa_advertiser', 'enforce_2fa_affiliate', 'advertiser_wallet_billing'];

// ── AJAX TEST FRAUD API ENDPOINT ───────────────────────────────────────────
// Verifies a fraud API's credentials by hitting the live API with a known IP
// (8.8.8.8). Returns Active / Inactive / Error so the UI can render a status
// badge and persist the last-test result for display next page load.
// ── Test global postback ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['test_global_postback'])) {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    if (!verifyCsrf($_POST['csrf'] ?? '')) { echo json_encode(['message'=>'CSRF error']); exit; }
    $gpUrl = setting('global_postback_url', '');
    if (!$gpUrl) { echo json_encode(['message'=>'No global postback URL configured.']); exit; }
    $testReplacements = [
        '{click_id}'      => 'TEST_CLICK_ID_123',
        '{aff_click_id}'  => 'TEST_AFF_CLICK_456',
        '{affiliate_id}'  => '1',
        '{aff_id}'        => '1',
        '{offer_id}'      => '1',
        '{campaign_id}'   => '1',
        '{conversion_id}' => '0',
        '{payout}'        => '3.60',
        '{revenue}'       => '5.00',
        '{status}'        => 'approved',
        '{transaction_id}'=> 'TEST_TXN_' . time(),
        '{sub1}'          => 'test_sub1',
        '{sub2}'          => '',
        '{sub3}'          => '',
        '{sub4}'          => '',
        '{sub5}'          => '',
        '{country}'       => 'US',
        '{device}'        => 'desktop',
    ];
    $firedUrl = strtr($gpUrl, $testReplacements);
    $ch = curl_init($firedUrl);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>5, CURLOPT_FOLLOWLOCATION=>true, CURLOPT_SSL_VERIFYPEER=>false, CURLOPT_USERAGENT=>'eliteali.com-Tracker/1.0']);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = $resp === false ? curl_error($ch) : '';
    curl_close($ch);
    $ok = $code >= 200 && $code < 300;
    echo json_encode([
        'message'  => ($ok ? '✅ Success' : '❌ Failed') . " (HTTP $code)\n\nURL fired:\n$firedUrl" . ($err ? "\n\nError: $err" : "\n\nResponse: " . substr((string)$resp, 0, 300)),
        'code'     => $code,
        'ok'       => $ok,
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['ajax'] ?? '') === 'test_fraud_api') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        echo json_encode(['ok' => false, 'status' => 'error', 'message' => 'Invalid CSRF']);
        exit;
    }
    require_once __DIR__ . '/../../core/fraud.php';
    $api = strtolower(trim($_POST['api'] ?? ''));
    // Use the value the user just typed (so they can test BEFORE saving), and
    // fall back to the persisted value when the form field is empty.
    $apiKey = trim((string)($_POST['key'] ?? ''));
    if ($apiKey === '') {
        $keyMap = ['ipqs' => 'ipqs_key', 'proxycheck' => 'proxycheck_key', 'iphub' => 'iphub_key'];
        $apiKey = (string)setting($keyMap[$api] ?? '', '');
    }
    $result = FraudDetector::testApi($api, $apiKey);
    FraudDetector::recordApiStatus($api, $result, $user['id'] ?? null);
    echo json_encode([
        'ok' => $result['ok'],
        'status' => $result['status'],
        'message' => $result['message'],
        'latency_ms' => $result['latency_ms'],
        'tested_at' => date('H:i:s'),
    ]);
    exit;
}

// ── AJAX TEST SHORTENER ENDPOINT ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['ajax'] ?? '') === 'test_shortener') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF']);
        exit;
    }
    $testUrl = 'https://example.com/eliteali-test-' . time();
    $short = shortenUrl($testUrl, $user['id'] ?? 0);
    if ($short) {
        echo json_encode(['ok' => true, 'short' => $short]);
    } else {
        $err = function_exists('shortenUrlLastError') ? shortenUrlLastError() : 'unknown';
        echo json_encode(['ok' => false, 'error' => $err]);
    }
    exit;
}

// ── AJAX SAVE ENDPOINT ─────────────────────────────────────────────────────
// Bypasses native form submission entirely. Returns JSON.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['ajax'] ?? '') === 'save') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF — please reload and try again']);
        exit;
    }
    $saved = 0; $failed = [];
    foreach ($SETTINGS_FIELDS as $field) {
        $val = in_array($field, $SETTINGS_CHECKBOXES) ? (isset($_POST[$field]) ? '1' : '0') : (string)($_POST[$field] ?? '');
        try {
            updateSetting($field, $val);
            $saved++;
        } catch (Exception $e) {
            $failed[] = "$field: " . $e->getMessage();
        }
    }
    if (!empty($failed)) {
        echo json_encode(['ok' => false, 'saved' => $saved, 'error' => 'Saved ' . $saved . ' but: ' . implode('; ', array_slice($failed, 0, 3))]);
    } else {
        echo json_encode(['ok' => true, 'saved' => $saved, 'time' => date('H:i:s')]);
    }
    exit;
}

// Resolve the uploads directory robustly. DOCUMENT_ROOT is unreliable on
// shared hosting (PHP-FPM, symlinked vhosts) so prefer a path computed from
// __DIR__ which always points at /admin/pages/settings.php.
function resolveUploadsDir(): string {
    $candidates = array_filter([
        realpath(__DIR__ . '/../..') ? realpath(__DIR__ . '/../..') . '/assets/uploads/' : null,
        !empty($_SERVER['DOCUMENT_ROOT']) ? rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/assets/uploads/' : null,
        getcwd() . '/assets/uploads/',
    ]);
    foreach ($candidates as $dir) {
        $parent = dirname($dir);
        if (is_dir($parent) && (is_dir($dir) || @mkdir($dir, 0755, true))) {
            return $dir;
        }
    }
    // Last-resort: try to create from __DIR__
    $fallback = realpath(__DIR__ . '/../..') . '/assets/uploads/';
    @mkdir($fallback, 0755, true);
    return $fallback;
}

// ── AJAX FILE UPLOAD ENDPOINT ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['ajax'] ?? '') === 'upload') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    if (empty($_POST) && !empty($_SERVER['CONTENT_LENGTH'])) {
        echo json_encode(['ok' => false, 'error' => 'File too large for server (post_max_size=' . (ini_get('post_max_size') ?: 'unknown') . ', sent ' . round((int)$_SERVER['CONTENT_LENGTH']/1048576, 2) . ' MB)']);
        exit;
    }
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF — please reload the page']);
        exit;
    }
    $key = $_POST['file_key'] ?? '';
    if (!in_array($key, ['logo','favicon','login_logo'])) {
        echo json_encode(['ok' => false, 'error' => 'Invalid file key: ' . $key]);
        exit;
    }
    if (empty($_FILES[$key]) || (int)$_FILES[$key]['error'] !== UPLOAD_ERR_OK) {
        $err = (int)($_FILES[$key]['error'] ?? UPLOAD_ERR_NO_FILE);
        $codes = [
            UPLOAD_ERR_INI_SIZE  => 'File exceeds upload_max_filesize=' . (ini_get('upload_max_filesize') ?: 'unknown'),
            UPLOAD_ERR_FORM_SIZE => 'File exceeds form MAX_FILE_SIZE',
            UPLOAD_ERR_PARTIAL   => 'Partial upload — try again',
            UPLOAD_ERR_NO_FILE   => 'No file received',
            UPLOAD_ERR_NO_TMP_DIR=> 'Server has no temp directory configured',
            UPLOAD_ERR_CANT_WRITE=> 'Server cannot write to disk (check permissions)',
            UPLOAD_ERR_EXTENSION => 'Upload blocked by PHP extension',
        ];
        echo json_encode(['ok' => false, 'error' => $codes[$err] ?? "Upload error code $err"]);
        exit;
    }
    $ext = strtolower(pathinfo($_FILES[$key]['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['png','jpg','jpeg','gif','svg','ico','webp'])) {
        echo json_encode(['ok' => false, 'error' => "Unsupported file type: .$ext (allowed: png, jpg, gif, svg, ico, webp)"]);
        exit;
    }

    $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
    if ($finfo) {
        $mime = finfo_file($finfo, $_FILES[$key]['tmp_name']);
        finfo_close($finfo);
        $allowedMimes = ['image/png', 'image/jpeg', 'image/gif', 'image/svg+xml', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/webp', 'text/xml', 'text/plain'];
        if (!in_array($mime, $allowedMimes)) {
            echo json_encode(['ok' => false, 'error' => "Invalid file content detected: $mime"]);
            exit;
        }
    }
    
    // Additional SVG validation (block XSS vectors)
    if ($ext === 'svg') {
        $content = (string)file_get_contents($_FILES[$key]['tmp_name']);
        if (stripos($content, '<svg') === false || preg_match('/<\s*(script|iframe|object|embed|foreignObject)\b|\bon[a-z]+\s*=|javascript\s*:/i', $content)) {
            echo json_encode(['ok' => false, 'error' => "Invalid or unsafe SVG file."]);
            exit;
        }
    }

    $uploadDir = resolveUploadsDir();
    if (!is_dir($uploadDir)) {
        echo json_encode(['ok' => false, 'error' => 'Upload directory does not exist and could not be created: ' . $uploadDir]);
        exit;
    }
    if (!is_writable($uploadDir)) {
        echo json_encode(['ok' => false, 'error' => 'Upload directory is not writable: ' . $uploadDir . ' — please CHMOD it to 755 or 775']);
        exit;
    }
    $fname = $key . '.' . $ext;
    $dest = $uploadDir . $fname;
    if (!@move_uploaded_file($_FILES[$key]['tmp_name'], $dest)) {
        $err = error_get_last();
        echo json_encode(['ok' => false, 'error' => 'Failed to write file to ' . $dest . ($err ? ' — ' . $err['message'] : '')]);
        exit;
    }
    @chmod($dest, 0644);
    $path = '/assets/uploads/' . $fname;
    updateSetting($key . '_path', $path);
    echo json_encode(['ok' => true, 'path' => $path, 'size' => filesize($dest)]);
    exit;
}

// ── REGULAR POST FALLBACK (handles native form submit if JS fails) ─────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Detect truncated POST body — happens when a file upload exceeds php.ini
    // post_max_size or upload_max_filesize. PHP silently empties $_POST/$_FILES.
    if (empty($_POST) && !empty($_SERVER['CONTENT_LENGTH'])) {
        $maxPost = ini_get('post_max_size') ?: 'unknown';
        $maxFile = ini_get('upload_max_filesize') ?: 'unknown';
        $sentMb = round((int)$_SERVER['CONTENT_LENGTH']/1048576, 2);
        flash('danger', "Form data was too large ({$sentMb} MB sent, server limit post_max_size=$maxPost / upload_max_filesize=$maxFile). Choose a smaller image, or ask your host to raise these PHP limits.");
        redirect('/admin/settings');
    }
    // Detect max_input_vars truncation — when too many form fields, PHP drops some
    $maxInputVars = (int)ini_get('max_input_vars') ?: 1000;
    if (count($_POST) >= $maxInputVars) {
        flash('danger', "Too many form fields submitted (limit: $maxInputVars). Ask your host to raise PHP's max_input_vars.");
        redirect('/admin/settings');
    }
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        flash('danger', 'Invalid CSRF token. Reload the page and try again.');
        redirect('/admin/settings');
    }

    // Handle file uploads for branding (inline — fail gracefully per file)
    $uploadDir = resolveUploadsDir();
    $uploadErrors = [];
    if (!is_dir($uploadDir) || !is_writable($uploadDir)) {
        $uploadErrors[] = 'Upload directory not writable: ' . $uploadDir;
    }
    foreach (['logo', 'favicon', 'login_logo'] as $fileKey) {
        if (empty($_FILES[$fileKey])) continue;
        $err = (int)$_FILES[$fileKey]['error'];
        if ($err === UPLOAD_ERR_NO_FILE) continue; // user didn't select a file — fine
        if ($err !== UPLOAD_ERR_OK) {
            $codes = [
                UPLOAD_ERR_INI_SIZE  => 'exceeds upload_max_filesize',
                UPLOAD_ERR_FORM_SIZE => 'exceeds form MAX_FILE_SIZE',
                UPLOAD_ERR_PARTIAL   => 'partial upload',
                UPLOAD_ERR_NO_TMP_DIR=> 'no temp directory',
                UPLOAD_ERR_CANT_WRITE=> 'cannot write to disk',
                UPLOAD_ERR_EXTENSION => 'blocked by extension',
            ];
            $uploadErrors[] = "$fileKey: " . ($codes[$err] ?? "error code $err");
            continue;
        }
        $ext = strtolower(pathinfo($_FILES[$fileKey]['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['png','jpg','jpeg','gif','svg','ico','webp'])) {
            $uploadErrors[] = "$fileKey: unsupported file type ($ext)";
            continue;
        }

        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
        if ($finfo) {
            $mime = finfo_file($finfo, $_FILES[$fileKey]['tmp_name']);
            finfo_close($finfo);
            $allowedMimes = ['image/png', 'image/jpeg', 'image/gif', 'image/svg+xml', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/webp', 'text/xml', 'text/plain'];
            if (!in_array($mime, $allowedMimes)) {
                $uploadErrors[] = "$fileKey: invalid file content detected ($mime)";
                continue;
            }
        }
        
        // Additional SVG validation (block XSS vectors)
        if ($ext === 'svg') {
            $content = (string)file_get_contents($_FILES[$fileKey]['tmp_name']);
            if (stripos($content, '<svg') === false || preg_match('/<\s*(script|iframe|object|embed|foreignObject)\b|\bon[a-z]+\s*=|javascript\s*:/i', $content)) {
                $uploadErrors[] = "$fileKey: invalid or unsafe SVG file";
                continue;
            }
        }

        $fname = $fileKey . '.' . $ext;
        if (!move_uploaded_file($_FILES[$fileKey]['tmp_name'], $uploadDir . $fname)) {
            $uploadErrors[] = "$fileKey: failed to write file";
            continue;
        }
        updateSetting($fileKey . '_path', '/assets/uploads/' . $fname);
    }

    $saved = 0;
    $failed = [];
    foreach ($SETTINGS_FIELDS as $field) {
        $val = in_array($field, $SETTINGS_CHECKBOXES) ? (isset($_POST[$field]) ? '1' : '0') : (string)($_POST[$field] ?? '');
        try {
            updateSetting($field, $val);
            $saved++;
        } catch (Exception $e) {
            $failed[] = $field . ': ' . $e->getMessage();
        }
    }

    $msgs = [];
    if (!empty($failed)) $msgs[] = 'DB errors: ' . implode('; ', array_slice($failed, 0, 3));
    if (!empty($uploadErrors)) $msgs[] = 'Upload errors: ' . implode('; ', $uploadErrors);
    if (!empty($msgs)) {
        flash('danger', "Saved $saved setting(s) — but " . implode(' · ', $msgs));
        $_GET['save_status'] = 'partial';
    } else {
        flash('success', "✓ Settings saved successfully ($saved fields updated).");
        $_GET['save_status'] = 'ok';
        try {
            require_once __DIR__ . '/../../core/services/AuditService.php';
            (new AuditService($db))->log((int)($user['id'] ?? 0) ?: null, (string)($user['role'] ?? 'admin'), 'settings.updated', 'settings', 'global', null, ['fields_updated' => $saved], 'Platform settings updated');
        } catch (Throwable $e) {}
    }
    $_GET['saved'] = time();
    $_GET['save_count'] = $saved;
    // Continue to the page render below — DON'T redirect, so feedback is guaranteed
    // to be visible even if redirects/headers/sessions misbehave.
}

// Load all settings
$allSettings = [];
$rows = $db->query("SELECT setting_key, setting_value FROM settings")->fetchAll();
foreach ($rows as $r) $allSettings[$r['setting_key']] = $r['setting_value'];

function s(string $key, $default = '') {
    global $allSettings;
    return $allSettings[$key] ?? $default;
}
function sChecked(string $key): string {
    global $allSettings;
    return ($allSettings[$key] ?? '0') === '1' ? 'checked' : '';
}
?>

<?php if (isset($_GET['saved'])):
  $saveOk = ($_GET['save_status'] ?? '') === 'ok';
  $saveCount = (int)($_GET['save_count'] ?? 0);
?>
<div class="alert alert-<?= $saveOk ? 'success' : 'warning' ?>" style="margin-bottom:14px;border-left:4px solid <?= $saveOk ? 'var(--green)' : 'var(--yellow)' ?>;font-size:14px;font-weight:500">
  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
  <span>
    <?php if ($saveOk): ?>
      ✓ Settings saved successfully — <?= $saveCount ?> field<?= $saveCount==1?'':'s' ?> updated at <?= date('H:i:s', (int)$_GET['saved']) ?>
    <?php else: ?>
      Settings save completed with warnings. Check the message below.
    <?php endif; ?>
  </span>
</div>
<?php endif; ?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Platform Settings</h1>
    <p>Configure your CPA tracking platform settings.</p>
  </div>
</div>

<form method="POST" action="" enctype="multipart/form-data" id="settingsForm">
<input type="hidden" name="csrf" value="<?= csrfToken() ?>">
<input type="hidden" name="_save_settings" value="1">

<div class="tabs-container">
<div class="tabs" data-tabs>
  <button type="button" class="tab-btn active" data-tab="tab-general">General</button>
  <button type="button" class="tab-btn" data-tab="tab-branding">Branding</button>
  <button type="button" class="tab-btn" data-tab="tab-fraud">Fraud Detection</button>
  <button type="button" class="tab-btn" data-tab="tab-smtp">SMTP / Email</button>
  <button type="button" class="tab-btn" data-tab="tab-email-templates">Email Templates</button>
  <button type="button" class="tab-btn" data-tab="tab-tracking">Tracking</button>
  <button type="button" class="tab-btn" data-tab="tab-postbacks">Global Postback</button>
  <button type="button" class="tab-btn" data-tab="tab-integrations">Integrations</button>
  <button type="button" class="tab-btn" data-tab="tab-registration">Registration</button>
  <button type="button" class="tab-btn" data-tab="tab-security">Security</button>
  <button type="button" class="tab-btn" data-tab="tab-footer">Footer</button>
  <button type="button" class="tab-btn" data-tab="tab-landing-campaigns">🏆 Top Campaigns</button>
</div>

<!-- General -->
<div class="tab-content active" id="tab-general">
  <div class="card">
    <div class="card-header"><span class="card-title">General Settings</span></div>
    <div class="card-body">
      <div class="form-row">
        <div class="form-group">
          <label>Site Name</label>
          <input type="text" name="site_name" class="form-control" value="<?= e(s('site_name', 'eliteali.com')) ?>">
        </div>
        <div class="form-group">
          <label>Site URL</label>
          <input type="url" name="site_url" class="form-control" value="<?= e(s('site_url')) ?>">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Currency</label>
          <select name="currency" class="form-select">
            <option value="USD" <?= s('currency') === 'USD' ? 'selected' : '' ?>>USD ($)</option>
            <option value="EUR" <?= s('currency') === 'EUR' ? 'selected' : '' ?>>EUR (€)</option>
            <option value="GBP" <?= s('currency') === 'GBP' ? 'selected' : '' ?>>GBP (£)</option>
            <option value="BTC" <?= s('currency') === 'BTC' ? 'selected' : '' ?>>BTC</option>
          </select>
        </div>
        <div class="form-group">
          <label>Timezone</label>
          <select name="timezone" class="form-select">
            <?php foreach (DateTimeZone::listIdentifiers() as $tz): ?>
            <option value="<?= $tz ?>" <?= s('timezone') === $tz ? 'selected' : '' ?>><?= $tz ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Minimum Payout ($)</label>
          <input type="number" step="0.01" name="min_payout" class="form-control" value="<?= e(s('min_payout', '200')) ?>">
        </div>
        <div class="form-group">
          <label>Google Analytics ID</label>
          <input type="text" name="google_analytics_id" class="form-control" value="<?= e(s('google_analytics_id')) ?>" placeholder="G-XXXXXXXXXX">
        </div>
      </div>
      <div style="display:flex;flex-direction:column;gap:14px">
        <label class="form-check">
          <input type="checkbox" name="require_affiliate_approval" <?= sChecked('require_affiliate_approval') ?>>
          <div class="form-check-indicator"></div>
          <span class="form-check-label">Require admin approval for new affiliate accounts</span>
        </label>
        <label class="form-check">
          <input type="checkbox" name="auto_approve_conversions" <?= sChecked('auto_approve_conversions') ?>>
          <div class="form-check-indicator"></div>
          <span class="form-check-label">Auto-approve all incoming conversions</span>
        </label>
        <label class="form-check">
          <input type="checkbox" name="auto_hide_conversions" <?= sChecked('auto_hide_conversions') ?>>
          <div class="form-check-indicator"></div>
          <span class="form-check-label">Auto-hide conversions (hide from affiliates until approved)</span>
        </label>
      </div>
    </div>
  </div>
</div>

<!-- Fraud Detection -->
<?php
require_once __DIR__ . '/../../core/fraud.php';
$apiStatuses = FraudDetector::getApiStatuses();
function pbStatusBadge(?array $s): string {
    if (!$s) return '<span class="badge badge-pending" style="font-size:10px">untested</span>';
    $st = (string)($s['status'] ?? 'untested');
    $cls = ['active'=>'approved','inactive'=>'pending','error'=>'rejected','untested'=>'pending'][$st] ?? 'pending';
    $tip = htmlspecialchars((string)($s['message'] ?? '') . ' — ' . (string)($s['tested_at'] ?? ''), ENT_QUOTES, 'UTF-8');
    return '<span class="badge badge-' . $cls . '" style="font-size:10px" data-tooltip="' . $tip . '">' . htmlspecialchars($st, ENT_QUOTES, 'UTF-8') . '</span>';
}
?>
<div class="tab-content" id="tab-fraud">

  <!-- Master Toggle Card -->
  <div class="card" style="margin-bottom:16px;border:2px solid <?= s('fraud_enabled','1') === '1' ? 'rgba(16,185,129,.35)' : 'rgba(239,68,68,.35)' ?>">
    <div class="card-body" style="display:flex;align-items:center;gap:18px;padding:18px 22px">
      <div style="font-size:28px"><?= s('fraud_enabled','1') === '1' ? '🛡️' : '⚪' ?></div>
      <div style="flex:1">
        <div style="font-size:15px;font-weight:700">Fraud Detection System</div>
        <div style="font-size:12.5px;color:var(--text-muted);margin-top:2px">
          Master switch. When OFF, every traffic source is allowed through unflagged — useful for debugging.
        </div>
      </div>
      <label class="form-check" style="margin:0">
        <input type="checkbox" name="fraud_enabled" <?= sChecked('fraud_enabled', '1') ?>>
        <div class="form-check-indicator"></div>
        <span class="form-check-label" style="font-weight:600;color:<?= s('fraud_enabled','1') === '1' ? 'var(--green)' : 'var(--text-muted)' ?>">
          <?= s('fraud_enabled','1') === '1' ? 'ENABLED' : 'DISABLED' ?>
        </span>
      </label>
    </div>
  </div>

  <!-- Detection Modules -->
  <div class="card" style="margin-bottom:16px">
    <div class="card-header"><span class="card-title">Detection Modules</span></div>
    <div class="card-body">
      <div style="display:flex;flex-direction:column;gap:14px;margin-bottom:18px">
        <label class="form-check">
          <input type="checkbox" name="fraud_vpn" <?= sChecked('fraud_vpn') ?>>
          <div class="form-check-indicator"></div>
          <span class="form-check-label"><strong>VPN/Proxy Detection</strong> – Flag clicks from VPNs and proxies</span>
        </label>
        <label class="form-check">
          <input type="checkbox" name="fraud_bot" <?= sChecked('fraud_bot') ?>>
          <div class="form-check-indicator"></div>
          <span class="form-check-label"><strong>Bot Detection</strong> – Flag clicks from known bots and crawlers</span>
        </label>
        <label class="form-check">
          <input type="checkbox" name="fraud_duplicate" <?= sChecked('fraud_duplicate') ?>>
          <div class="form-check-indicator"></div>
          <span class="form-check-label"><strong>Duplicate Click Detection</strong> – Flag duplicate clicks from same IP</span>
        </label>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Duplicate Window (hours)</label>
          <input type="number" name="fraud_duplicate_window" class="form-control" value="<?= e(s('fraud_duplicate_window', '24')) ?>" min="1" max="720">
          <small style="color:var(--text-muted);font-size:11px">Clicks from same IP within this window are flagged as duplicate</small>
        </div>
      </div>
    </div>
  </div>

  <!-- Proxy/VPN Block & Whitelist — prominent toggle card -->
  <?php
    $blockActive = s('block_proxy_vpn', '0') === '1';
    $blockBorderColor = $blockActive ? 'rgba(239,68,68,.45)' : 'rgba(100,116,139,.25)';
    $blockStatusColor = $blockActive ? 'var(--red,#ef4444)' : 'var(--text-muted)';

    // Gather a live 24h block count for the badge
    $blockCount24h = 0;
    try {
        $blockCount24h = (int)db()->query("SELECT COUNT(*) FROM blocked_traffic_log WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
    } catch (Exception $e) {}
  ?>
  <div class="card" style="margin-bottom:16px;border:2px solid <?= $blockBorderColor ?>">
    <!-- Toggle header row -->
    <div class="card-body" style="display:flex;align-items:center;gap:18px;padding:18px 22px;border-bottom:1px solid var(--border)">
      <div style="font-size:28px"><?= $blockActive ? '🚫' : '🔓' ?></div>
      <div style="flex:1">
        <div style="font-size:15px;font-weight:700">Proxy / VPN / Tor / Datacenter Blocking</div>
        <div style="font-size:12.5px;color:var(--text-muted);margin-top:3px">
          Real-time VPN, proxy, Tor and datacenter detection runs at the click router — before the offer URL is revealed or a click is counted. <strong>Built-in detection</strong> (CIDR ranges, ASN/ISP heuristics, header fingerprinting) works with no API keys. Optional API keys add a second accuracy layer.
          <?php if ($blockCount24h > 0): ?>
            <span style="margin-left:8px;padding:2px 8px;background:rgba(239,68,68,.12);color:var(--red,#ef4444);border-radius:20px;font-size:11px;font-weight:600">
              <?= number_format($blockCount24h) ?> blocked in last 24 h
            </span>
          <?php endif; ?>
        </div>
      </div>
      <label class="form-check" style="margin:0">
        <input type="checkbox" name="block_proxy_vpn" <?= sChecked('block_proxy_vpn') ?>>
        <div class="form-check-indicator"></div>
        <span class="form-check-label" style="font-weight:600;color:<?= $blockStatusColor ?>">
          <?= $blockActive ? 'BLOCKING ACTIVE' : 'DISABLED' ?>
        </span>
      </label>
    </div>

    <!-- What gets blocked -->
    <div class="card-body" style="padding:16px 22px;border-bottom:1px solid var(--border)">
      <div style="font-size:12px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.04em;margin-bottom:12px">Blocked Traffic Types</div>
      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:10px">
        <?php
        $types = [
          ['🛡️', 'VPN / Active VPN',    'Detected via built-in CIDR/ISP database + ProxyCheck &amp; IPQS'],
          ['🧅', 'Tor Exit Nodes',       'Known Tor exit ranges via built-in DB + ProxyCheck &amp; IPQS'],
          ['🔀', 'Open Proxies',         'HTTP/SOCKS proxy headers + residential proxies via intelligence APIs'],
          ['🏢', 'Datacenter / Hosting', 'AWS, GCP, Azure, DO, Hetzner etc. via built-in CIDR ranges &amp; ASN'],
          ['🤖', 'Bots &amp; Crawlers',      'Known bot user-agents and empty / suspicious UA strings'],
          ['⛔', 'Manually Banned IPs',  'IPs you have explicitly banned via the IP Bans page'],
        ];
        foreach ($types as [$icon, $label, $desc]): ?>
        <div style="padding:10px 12px;background:<?= $blockActive ? 'rgba(239,68,68,.06)' : 'rgba(100,116,139,.05)' ?>;border:1px solid <?= $blockActive ? 'rgba(239,68,68,.15)' : 'var(--border)' ?>;border-radius:8px">
          <div style="font-size:14px;margin-bottom:3px"><?= $icon ?> <strong style="font-size:12.5px"><?= $label ?></strong></div>
          <div style="font-size:11px;color:var(--text-muted)"><?= $desc ?></div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- Whitelist & redirect options -->
    <div class="card-body" style="padding:16px 22px;border-bottom:1px solid var(--border)">
      <div style="display:flex;flex-direction:column;gap:14px;margin-bottom:18px">
        <label class="form-check">
          <input type="checkbox" name="ip_whitelist_enabled" <?= sChecked('ip_whitelist_enabled') ?>>
          <div class="form-check-indicator"></div>
          <span class="form-check-label">
            <strong>Enable IP Whitelist</strong> – Trusted IPs bypass all fraud checks entirely.
            Manage entries on <a href="/admin/ip-whitelist" style="color:var(--purple-light)">/admin/ip-whitelist</a>.
          </span>
        </label>
      </div>
      <div class="form-group" style="max-width:540px;margin-bottom:0">
        <label>Block Redirect URL <span style="font-weight:400;color:var(--text-muted)">(optional)</span></label>
        <input type="url" name="block_redirect_url" class="form-control" value="<?= e(s('block_redirect_url')) ?>" placeholder="https://example.com/blocked">
        <small style="color:var(--text-muted);font-size:11px">If set, blocked traffic redirects here instead of returning HTTP 403. Leave blank for a hard-block (no redirect).</small>
      </div>
    </div>

    <!-- Log link -->
    <div class="card-body" style="padding:12px 22px;background:rgba(124,58,237,.04)">
      <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
        <span style="font-size:12px;color:var(--text-muted)">
          Every blocked request is logged with IP, country, reason, user-agent, campaign and timestamp.
        </span>
        <a href="/admin/blocked-traffic" class="btn btn-secondary btn-sm" style="white-space:nowrap">
          📋 View Blocking Log<?= $blockCount24h > 0 ? ' <span style="background:var(--red,#ef4444);color:#fff;border-radius:20px;padding:1px 7px;font-size:10px;margin-left:4px">' . number_format($blockCount24h) . '</span>' : '' ?>
        </a>
      </div>
    </div>
  </div>

  <!-- Score Only Mode + Auto-Block Fraud Conversions -->
  <div class="card" style="margin-bottom:16px;border:2px solid <?= s('score_only_mode','0') === '1' ? 'rgba(245,158,11,.35)' : 'var(--border)' ?>">
    <div class="card-header">
      <span class="card-title">⚖️ Score Only Mode</span>
      <span style="font-size:12px;color:var(--text-muted)">When ON — no traffic is blocked; fraud scores are recorded for manual review</span>
    </div>
    <div class="card-body">
      <div style="display:flex;align-items:center;gap:12px;margin-bottom:12px;padding:14px;background:rgba(245,158,11,.07);border:1px solid rgba(245,158,11,.2);border-radius:8px">
        <label class="form-check" style="margin:0;cursor:pointer">
          <input type="checkbox" name="score_only_mode" <?= sChecked('score_only_mode') ?>>
          <span class="form-check-label" style="font-weight:600;color:<?= s('score_only_mode','0') === '1' ? 'var(--warning,#f59e0b)' : 'var(--text-muted)' ?>">
            <?= s('score_only_mode','0') === '1' ? 'SCORE ONLY — No blocking active' : 'Disabled (blocking active)' ?>
          </span>
        </label>
      </div>
      <p style="font-size:12px;color:var(--text-muted);margin:0">
        When enabled: all traffic and conversions pass through regardless of fraud detection results.
        Fraud scores (0–100) are still calculated and displayed in reports for manual review.
        Admin can then manually approve, reject, or mark conversions as fraud from the Conversions page.
      </p>
    </div>
  </div>

  <div class="card" style="margin-bottom:16px">
    <div class="card-header"><span class="card-title">🚫 Auto-Block Fraud Conversions</span></div>
    <div class="card-body">
      <label class="form-check" style="margin-bottom:12px;cursor:pointer">
        <input type="checkbox" name="auto_block_fraud_conv" <?= sChecked('auto_block_fraud_conv') ?>>
        <span class="form-check-label"><strong>Auto-reject conversions with high fraud score</strong> – Conversions whose click had a fraud score at or above the threshold are automatically rejected.</span>
      </label>
      <div style="margin-top:10px">
        <label class="form-label" style="font-weight:600;font-size:13px">Fraud Score Threshold (0–100)</label>
        <div style="display:flex;align-items:center;gap:10px;max-width:320px">
          <input type="number" name="fraud_conv_threshold" class="form-control" value="<?= e(s('fraud_conv_threshold', '70')) ?>" min="1" max="100" style="width:110px">
          <span style="font-size:12px;color:var(--text-muted)">Block conversions if fraud score ≥ this value (recommended: 70–85)</span>
        </div>
      </div>
      <div style="margin-top:10px;padding:10px 14px;background:rgba(239,68,68,.07);border-radius:8px;font-size:12px;color:var(--text-muted)">
        ⚠️ Score Only Mode overrides this setting — no conversions are auto-blocked when Score Only Mode is active.
      </div>
    </div>
  </div>

  <!-- Fraud APIs with Test buttons -->
  <div class="card" style="margin-bottom:16px">
    <div class="card-header"><span class="card-title">Fraud Detection APIs</span></div>
    <div class="card-body">

      <!-- IPQualityScore -->
      <div style="border:1px solid var(--border);border-radius:10px;padding:16px;margin-bottom:14px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;flex-wrap:wrap;gap:8px">
          <div>
            <strong style="font-size:14px">IPQualityScore</strong>
            <span id="status-ipqs" style="margin-left:8px"><?= pbStatusBadge($apiStatuses['ipqs'] ?? null) ?></span>
          </div>
          <button type="button" class="btn btn-secondary btn-sm test-api-btn" data-api="ipqs" data-key-input="ipqs_key">▶ Test API</button>
        </div>
        <p style="font-size:12px;color:var(--text-muted);margin-bottom:10px">
          Returns 0–100 fraud score plus VPN / proxy / Tor / bot / abuse flags. Free tier: 5,000 lookups/mo from <a href="https://www.ipqualityscore.com/" target="_blank" style="color:var(--purple-light)">ipqualityscore.com</a>.
        </p>
        <div class="form-row">
          <div class="form-group">
            <label>IPQS API Key</label>
            <input type="text" name="ipqs_key" id="ipqs_key" class="form-control" value="<?= e(s('ipqs_key')) ?>" placeholder="Your IPQS private key">
          </div>
          <div class="form-group">
            <label>Threshold (0–100)</label>
            <input type="number" name="ipqs_threshold" class="form-control" value="<?= e(s('ipqs_threshold', '75')) ?>" min="1" max="100" placeholder="75">
            <small style="color:var(--text-muted);font-size:11px">Clicks with score ≥ threshold are flagged. Recommended: 75–85.</small>
          </div>
        </div>
      </div>

      <!-- ProxyCheck.io -->
      <div style="border:1px solid var(--border);border-radius:10px;padding:16px;margin-bottom:14px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;flex-wrap:wrap;gap:8px">
          <div>
            <strong style="font-size:14px">ProxyCheck.io</strong>
            <span id="status-proxycheck" style="margin-left:8px"><?= pbStatusBadge($apiStatuses['proxycheck'] ?? null) ?></span>
          </div>
          <button type="button" class="btn btn-secondary btn-sm test-api-btn" data-api="proxycheck" data-key-input="proxycheck_key">▶ Test API</button>
        </div>
        <p style="font-size:12px;color:var(--text-muted);margin-bottom:10px">Free tier from <a href="https://proxycheck.io/" target="_blank" style="color:var(--purple-light)">proxycheck.io</a>.</p>
        <div class="form-group">
          <label>ProxyCheck API Key</label>
          <input type="text" name="proxycheck_key" id="proxycheck_key" class="form-control" value="<?= e(s('proxycheck_key')) ?>" placeholder="Free key at proxycheck.io">
        </div>
      </div>

      <!-- IPHub -->
      <div style="border:1px solid var(--border);border-radius:10px;padding:16px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;flex-wrap:wrap;gap:8px">
          <div>
            <strong style="font-size:14px">IPHub</strong>
            <span id="status-iphub" style="margin-left:8px"><?= pbStatusBadge($apiStatuses['iphub'] ?? null) ?></span>
          </div>
          <button type="button" class="btn btn-secondary btn-sm test-api-btn" data-api="iphub" data-key-input="iphub_key">▶ Test API</button>
        </div>
        <p style="font-size:12px;color:var(--text-muted);margin-bottom:10px">Get key at <a href="https://iphub.info/" target="_blank" style="color:var(--purple-light)">iphub.info</a>.</p>
        <div class="form-group">
          <label>IPHub API Key</label>
          <input type="text" name="iphub_key" id="iphub_key" class="form-control" value="<?= e(s('iphub_key')) ?>" placeholder="Get key at iphub.info">
        </div>
      </div>

    </div>
  </div>

  <script>
  (function(){
    document.querySelectorAll('.test-api-btn').forEach(function(btn){
      btn.addEventListener('click', function(){
        var api = btn.dataset.api;
        var keyInput = document.getElementById(btn.dataset.keyInput);
        var key = keyInput ? keyInput.value.trim() : '';
        var badge = document.getElementById('status-' + api);
        var orig = btn.textContent;
        btn.disabled = true; btn.textContent = '⏳ Testing…';
        if (badge) badge.innerHTML = '<span class="badge badge-pending" style="font-size:10px">testing…</span>';
        var fd = new FormData();
        fd.append('csrf', (document.querySelector('input[name="csrf"]') || {}).value || '');
        fd.append('api', api);
        fd.append('key', key);
        fetch('?ajax=test_fraud_api', { method:'POST', body: fd })
          .then(function(r){ return r.json(); })
          .then(function(d){
            var cls = d.status === 'active' ? 'approved' : (d.status === 'error' ? 'rejected' : 'pending');
            var html = '<span class="badge badge-' + cls + '" style="font-size:10px" title="' + (d.message || '') + '">'
              + (d.status || 'error') + (d.latency_ms ? ' · ' + d.latency_ms + 'ms' : '') + '</span>';
            if (badge) badge.innerHTML = html;
            // Inline message under the test button
            var msg = btn.parentElement.parentElement.querySelector('.api-test-msg');
            if (!msg) {
              msg = document.createElement('div');
              msg.className = 'api-test-msg';
              msg.style.cssText = 'margin-top:8px;font-size:12px;padding:8px 10px;border-radius:6px';
              btn.parentElement.parentElement.appendChild(msg);
            }
            msg.style.background = d.ok ? 'rgba(16,185,129,.1)' : 'rgba(239,68,68,.1)';
            msg.style.color = d.ok ? 'var(--green)' : 'var(--red)';
            msg.textContent = (d.ok ? '✓ ' : '✗ ') + (d.message || 'Unknown') + ' (tested ' + (d.tested_at || '') + ')';
          })
          .catch(function(err){
            if (badge) badge.innerHTML = '<span class="badge badge-rejected" style="font-size:10px">error</span>';
          })
          .finally(function(){ btn.disabled = false; btn.textContent = orig; });
      });
    });
  })();
  </script>
</div>

<!-- SMTP -->
<div class="tab-content" id="tab-smtp">
  <div class="card">
    <div class="card-header"><span class="card-title">SMTP Email Configuration</span></div>
    <div class="card-body">
      <div class="form-row">
        <div class="form-group">
          <label>SMTP Host</label>
          <input type="text" name="smtp_host" class="form-control" value="<?= e(s('smtp_host')) ?>" placeholder="smtp.gmail.com">
        </div>
        <div class="form-group">
          <label>SMTP Port</label>
          <input type="number" name="smtp_port" class="form-control" value="<?= e(s('smtp_port', '587')) ?>">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>SMTP Username</label>
          <input type="text" name="smtp_user" class="form-control" value="<?= e(s('smtp_user')) ?>" placeholder="user@example.com">
        </div>
        <div class="form-group">
          <label>SMTP Password</label>
          <input type="password" name="smtp_pass" class="form-control" value="<?= e(s('smtp_pass')) ?>" placeholder="••••••••">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>From Email</label>
          <input type="email" name="smtp_from" class="form-control" value="<?= e(s('smtp_from')) ?>" placeholder="noreply@yoursite.com">
        </div>
        <div class="form-group">
          <label>From Name</label>
          <input type="text" name="smtp_name" class="form-control" value="<?= e(s('smtp_name')) ?>">
        </div>
      </div>
      <div class="form-group">
        <label>Encryption</label>
        <select name="smtp_encryption" class="form-select" style="width:200px">
          <option value="tls" <?= s('smtp_encryption') === 'tls' ? 'selected' : '' ?>>TLS (STARTTLS)</option>
          <option value="ssl" <?= s('smtp_encryption') === 'ssl' ? 'selected' : '' ?>>SSL</option>
          <option value="none" <?= s('smtp_encryption') === 'none' ? 'selected' : '' ?>>None</option>
        </select>
      </div>
    </div>
  </div>
</div>

<!-- Email Templates -->
<div class="tab-content" id="tab-email-templates">
<?php
$emailTemplates = [
    'registration' => [
        'label' => 'Registration Received',
        'desc'  => 'Sent to affiliate/advertiser immediately after signing up.',
        'vars'  => '{{username}}, {{email}}, {{role}}, {{site_name}}',
        'def_subject' => 'Welcome to ' . s('site_name','eliteali.com') . ' – Registration Received',
        'def_body'    => "<h2>Registration Received</h2>\n<p>Hi {{username}},</p>\n<p>Thank you for registering on {{site_name}}. Your account is currently under review.</p>\n<p>We'll notify you once your account has been approved.</p>",
    ],
    'account_approved' => [
        'label' => 'Account Approved',
        'desc'  => 'Sent when an affiliate or advertiser account is approved by admin.',
        'vars'  => '{{username}}, {{email}}, {{role}}, {{site_name}}, {{login_url}}',
        'def_subject' => 'Your ' . s('site_name','eliteali.com') . ' Account Has Been Approved!',
        'def_body'    => "<h2>Account Approved! 🎉</h2>\n<p>Hi {{username}},</p>\n<p>Your <strong>{{role}}</strong> account on {{site_name}} has been approved. You can now log in and get started.</p>\n<a href=\"{{login_url}}\" class=\"btn\">Log In Now</a>",
    ],
    'offer_approval_request' => [
        'label' => 'Offer Access Request Submitted',
        'desc'  => 'Sent to affiliate when they submit a request to join a restricted offer.',
        'vars'  => '{{username}}, {{email}}, {{offer_name}}, {{offer_id}}, {{site_name}}',
        'def_subject' => 'Offer Access Request Submitted – {{offer_name}}',
        'def_body'    => "<h2>Request Submitted</h2>\n<p>Hi {{username}},</p>\n<p>Your request to access <strong>{{offer_name}}</strong> has been submitted and is awaiting admin approval.</p>",
    ],
    'offer_approved' => [
        'label' => 'Offer Access Approved',
        'desc'  => 'Sent to affiliate when admin approves their offer access request.',
        'vars'  => '{{username}}, {{email}}, {{offer_name}}, {{offers_url}}, {{site_name}}',
        'def_subject' => 'Offer Access Approved – {{offer_name}}',
        'def_body'    => "<h2>Offer Access Approved! ✅</h2>\n<p>Hi {{username}},</p>\n<p>Your request to access <strong>{{offer_name}}</strong> has been approved.</p>\n<a href=\"{{offers_url}}\" class=\"btn\">View My Offers</a>",
    ],
    'offer_rejected' => [
        'label' => 'Offer Access Rejected',
        'desc'  => 'Sent to affiliate when admin rejects their offer access request.',
        'vars'  => '{{username}}, {{email}}, {{offer_name}}, {{site_name}}',
        'def_subject' => 'Offer Access Request Declined – {{offer_name}}',
        'def_body'    => "<h2>Offer Access Declined</h2>\n<p>Hi {{username}},</p>\n<p>Your request to access <strong>{{offer_name}}</strong> has been declined. Please contact your account manager.</p>",
    ],
    'invoice_generated' => [
        'label' => 'Invoice / E-View Generated',
        'desc'  => 'Sent to affiliate when a new invoice (e-view) is generated for them.',
        'vars'  => '{{username}}, {{email}}, {{amount}}, {{period}}, {{site_name}}',
        'def_subject' => 'Invoice Generated – {{amount}}',
        'def_body'    => "<h2>Invoice Generated</h2>\n<p>Hi {{username}},</p>\n<p>An invoice for <strong>{{amount}}</strong> has been generated for the period <strong>{{period}}</strong>.</p>",
    ],
    'invoice_paid' => [
        'label' => 'Invoice Paid',
        'desc'  => 'Sent to affiliate when their invoice/payment request is marked as paid.',
        'vars'  => '{{username}}, {{email}}, {{amount}}, {{site_name}}',
        'def_subject' => 'Payment Sent – {{amount}}',
        'def_body'    => "<h2>Payment Processed! 💸</h2>\n<p>Hi {{username}},</p>\n<p>Your payment of <strong>{{amount}}</strong> has been processed and is on its way to you.</p>",
    ],
    'new_offer' => [
        'label' => 'New Offer Advertisement',
        'desc'  => 'Broadcast to all active affiliates when a new public offer is created.',
        'vars'  => '{{username}}, {{email}}, {{offer_name}}, {{payout}}, {{payout_type}}, {{offers_url}}, {{site_name}}',
        'def_subject' => 'New Offer Available – {{offer_name}}',
        'def_body'    => "<h2>New Offer Available! 🚀</h2>\n<p>Hi {{username}},</p>\n<p>A new offer has just been added: <strong>{{offer_name}}</strong> — Payout: <strong>{{payout}}</strong> ({{payout_type}}).</p>\n<a href=\"{{offers_url}}\" class=\"btn\">View Offer</a>",
    ],
];
foreach ($emailTemplates as $key => $tpl):
    $savedSubject = s('email_tpl_subject_' . $key, '');
    $savedBody    = s('email_tpl_body_'    . $key, '');
    $displaySubject = $savedSubject !== '' ? $savedSubject : $tpl['def_subject'];
    $displayBody    = $savedBody    !== '' ? $savedBody    : $tpl['def_body'];
    $isCustomSubject = $savedSubject !== '' && $savedSubject !== $tpl['def_subject'];
    $isCustomBody    = $savedBody    !== '' && $savedBody    !== $tpl['def_body'];
?>
<div class="card" style="margin-bottom:16px">
  <div class="card-header" style="cursor:pointer;user-select:none" onclick="this.nextElementSibling.style.display=this.nextElementSibling.style.display==='none'?'block':'none'">
    <span class="card-title"><?= htmlspecialchars($tpl['label']) ?></span>
    <span style="font-size:12px;color:var(--text-muted);margin-left:8px"><?= htmlspecialchars($tpl['desc']) ?></span>
    <?php if ($isCustomSubject || $isCustomBody): ?>
    <span class="badge badge-info" style="margin-left:8px;font-size:10px">Customized</span>
    <?php endif; ?>
  </div>
  <div class="card-body">
    <div class="form-group" style="margin-bottom:12px">
      <label style="font-size:12px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.04em">Subject</label>
      <input type="text" name="email_tpl_subject_<?= $key ?>" class="form-control"
             value="<?= htmlspecialchars($displaySubject) ?>">
      <small style="color:var(--text-muted);font-size:11px">Default text pre-filled — edit to customize. Placeholders: <code><?= htmlspecialchars($tpl['vars']) ?></code></small>
    </div>
    <div class="form-group" style="margin-bottom:8px">
      <label style="font-size:12px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.04em">Body (HTML)</label>
      <textarea name="email_tpl_body_<?= $key ?>" class="form-control email-tpl-body" rows="6"
                style="font-family:monospace;font-size:13px;resize:vertical"
                data-default-subject="<?= htmlspecialchars($tpl['def_subject']) ?>"
                data-default-body="<?= htmlspecialchars($tpl['def_body']) ?>"><?= htmlspecialchars($displayBody) ?></textarea>
      <small style="color:var(--text-muted);font-size:11px">HTML is supported. Edit to customize. Same placeholders as above.</small>
    </div>
    <button type="button" class="btn btn-secondary btn-xs" onclick="resetEmailTemplate(this)">↻ Reset to Default</button>
  </div>
</div>
<?php endforeach; ?>
<script>
function resetEmailTemplate(btn) {
  const card = btn.closest('.card');
  const subject = card.querySelector('input[name^="email_tpl_subject_"]');
  const body    = card.querySelector('textarea.email-tpl-body');
  if (subject) subject.value = body.dataset.defaultSubject || '';
  if (body)    body.value    = body.dataset.defaultBody    || '';
}
</script>
</div>

<!-- Tracking -->
<div class="tab-content" id="tab-tracking">
  <div class="card">
    <div class="card-header"><span class="card-title">Tracking Configuration</span></div>
    <div class="card-body">
      <div class="alert alert-info">
        <div>
          <strong>Tracking URL format:</strong><br>
          <code style="font-family:monospace;font-size:12px;color:var(--cyan)"><?= e(s('site_url')) ?>/go/{CAMPAIGN_ID}</code>
          <br><small style="color:var(--text-muted);font-size:11px">Affiliates can append <code>?click_id=…&amp;source=…&amp;sub_id_1=…</code> from the Build Tracking Link dialog.</small>
        </div>
      </div>
      <div class="alert alert-info">
        <div>
          <strong>Advertiser postback URL (give this to advertisers):</strong><br>
          <code style="font-family:monospace;font-size:12px;color:var(--cyan)"><?= e(getTrackingDomain()) ?>/postback/?click_id={click_id}&payout={payout}</code>
          <br><small style="color:var(--text-muted);font-size:11px;margin-top:4px;display:block">Only <code>click_id</code> and <code>payout</code> are accepted. The advertiser must echo back the <code>{click_id}</code> we placed in their tracking URL. Conversions are recorded instantly and de-duplicated by <code>click_id</code>.</small>
        </div>
      </div>
      <div class="form-group">
        <label>Global Tracking Domain <small style="color:var(--text-muted);font-weight:400">(Optional. Overrides Site URL for affiliate tracking links)</small></label>
        <input type="url" name="global_tracking_domain" class="form-control" value="<?= e(s('global_tracking_domain')) ?>" placeholder="https://track.example.com/">
      </div>
      <div class="form-group">
        <label>Global Landing Page Domain <small style="color:var(--text-muted);font-weight:400">(Optional. Overrides Site URL for landing pages)</small></label>
        <input type="url" name="global_landing_domain" class="form-control" value="<?= e(s('global_landing_domain')) ?>" placeholder="https://land.example.com/">
      </div>
      <div class="form-group">
        <label>Smartlink Fallback URL</label>
        <input type="url" name="smartlink_fallback" class="form-control" value="<?= e(s('smartlink_fallback')) ?>" placeholder="https://yoursite.com/">
        <small style="color:var(--text-muted);font-size:11px;margin-top:4px;display:block">Redirect here when no smartlink offers match the visitor</small>
      </div>
    </div>
  </div>
</div>

<!-- Global Postback -->
<div class="tab-content" id="tab-postbacks">
  <div class="card">
    <div class="card-header"><span class="card-title">Global Postback</span></div>
    <div class="card-body">
      <div class="form-group">
        <label style="display:flex;align-items:center;gap:8px">
          <input type="checkbox" name="global_postback_enabled" value="1" <?= s('global_postback_enabled','1') === '1' ? 'checked' : '' ?>>
          <span>Enable global postback</span>
        </label>
        <small style="color:var(--text-muted);font-size:11px;margin-top:4px;display:block">When enabled, every recorded conversion immediately fires the URL below to your affiliate tracker.</small>
      </div>
      <div class="form-group">
        <label>Global Postback URL <span style="font-weight:400;color:var(--text-muted)">(fires automatically for every conversion network-wide)</span></label>
        <div style="display:flex;gap:8px;align-items:center">
          <input type="url" name="global_postback_url" id="globalPostbackUrlInput" class="form-control" value="<?= e(s('global_postback_url')) ?>" placeholder="https://yourtracker.com/postback?cid={click_id}&payout={payout}">
          <?php if (s('global_postback_url')): ?>
          <button type="button" class="btn btn-secondary btn-sm" onclick="testGlobalPostback()" style="white-space:nowrap">🔥 Test Fire</button>
          <?php endif; ?>
        </div>
        <small style="color:var(--text-muted);font-size:12px;margin-top:6px;display:block">Leave empty to disable. Macros below are replaced with real values from each conversion.</small>
      </div>

      <!-- Complete macro reference -->
      <div style="background:var(--bg-secondary);border:1px solid var(--border-color);border-radius:8px;padding:14px;margin-bottom:14px">
        <p style="font-size:11px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.05em;margin:0 0 10px">Available Macros — click to insert</p>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:6px">
          <?php
          $globalMacros = [
            '{click_id}'       => 'Our internal click ID — the value sent to the advertiser tracking URL',
            '{aff_click_id}'   => "Affiliate's own tracker click ID (what they passed as ?click_id= on the tracking link)",
            '{affiliate_id}'   => 'Numeric ID of the affiliate who generated this conversion',
            '{offer_id}'       => 'Numeric ID of the offer',
            '{campaign_id}'    => 'Numeric ID of the campaign (offer + affiliate pairing)',
            '{conversion_id}'  => 'Our internal conversion row ID',
            '{payout}'         => 'Affiliate payout amount (calculated per offer/campaign rules)',
            '{revenue}'        => 'Advertiser revenue (what the advertiser sent as ?revenue=)',
            '{status}'         => 'Conversion status: approved, pending, or rejected',
            '{transaction_id}' => 'Advertiser transaction/order ID (used for deduplication)',
            '{sub1}'           => 'Sub-parameter 1 from the original tracking link',
            '{sub2}'           => 'Sub-parameter 2',
            '{sub3}'           => 'Sub-parameter 3',
            '{sub4}'           => 'Sub-parameter 4',
            '{sub5}'           => 'Sub-parameter 5',
            '{country}'        => 'ISO country code of the visitor (e.g. US, GB)',
            '{device}'         => 'Device type: desktop, mobile, or tablet',
          ];
          foreach ($globalMacros as $macro => $desc): ?>
          <div onclick="insertMacro('globalPostbackUrlInput','<?= $macro ?>')"
               style="display:flex;align-items:flex-start;gap:8px;background:var(--bg-primary);border:1px solid var(--border-color);border-radius:6px;padding:7px 10px;cursor:pointer;transition:border-color .15s"
               onmouseover="this.style.borderColor='var(--primary)'" onmouseout="this.style.borderColor='var(--border-color)'">
            <code style="font-size:10px;color:var(--cyan);white-space:nowrap;font-family:'JetBrains Mono',monospace;flex-shrink:0;padding-top:1px"><?= e($macro) ?></code>
            <span style="font-size:11px;color:var(--text-muted);line-height:1.4"><?= e($desc) ?></span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- Important notes -->
      <div class="alert alert-info" style="margin-bottom:14px">
        <strong>How it works:</strong>
        <ol style="margin:6px 0 0 18px;padding:0;font-size:12px;line-height:1.6">
          <li>Advertiser fires <code><?= getTrackingDomain() ?>/postback/?click_id={click_id}&amp;payout={payout}</code></li>
          <li>We validate <code>click_id</code>, reject duplicates, and write the conversion immediately.</li>
          <li>The global postback URL is then fired to your affiliate tracker with the same <code>click_id</code> and <code>payout</code>.</li>
          <li>Every step is recorded in the postback log below.</li>
        </ol>
      </div>
      <div class="alert alert-warning" style="margin-bottom:0">
        <strong>Important:</strong> Use <code>{click_id}</code> if your tracker needs the
        ID you embedded in the advertiser's URL. Use <code>{aff_click_id}</code> if your
        tracker sent its own click ID when the visitor first clicked
        (e.g. Binom, Voluum, Redtrack append their own ID).
        Using the wrong one is the most common reason postbacks don't match.
      </div>
    </div>
  </div>

  <!-- Global Postback Logs -->
  <?php
  $gpLogs = [];
  try {
    $gpLogs = db()->query("SELECT pl.*, c.click_id conv_click_id, c.status conv_status, c.payout conv_payout FROM postback_logs pl LEFT JOIN conversions c ON c.id=pl.conversion_id WHERE pl.postback_id IS NULL ORDER BY pl.created_at DESC LIMIT 30")->fetchAll();
  } catch (Exception $e) {}
  if ($gpLogs): ?>
  <div class="card" style="margin-top:16px">
    <div class="card-header">
      <span class="card-title">Global Postback Log <span style="font-size:11px;font-weight:400;color:var(--text-muted)">(last 30 fires)</span></span>
    </div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Conv ID</th><th>Click ID</th><th>Status</th><th>Payout</th><th>HTTP</th><th>Result</th><th>URL Fired</th><th>Time</th></tr></thead>
        <tbody>
          <?php foreach ($gpLogs as $gl): ?>
          <tr>
            <td class="mono"><?= $gl['conversion_id'] ?></td>
            <td class="mono" style="font-size:10px;max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($gl['conv_click_id'] ?? '—') ?></td>
            <td><span class="badge badge-<?= $gl['conv_status'] === 'approved' ? 'approved' : ($gl['conv_status'] === 'pending' ? 'warning' : 'rejected') ?>"><?= e($gl['conv_status'] ?? '?') ?></span></td>
            <td class="text-success"><?= $gl['conv_payout'] !== null ? '$'.number_format($gl['conv_payout'],2) : '—' ?></td>
            <td class="mono" style="color:<?= (int)$gl['response_code'] >= 200 && (int)$gl['response_code'] < 300 ? 'var(--green)' : 'var(--red)' ?>"><?= $gl['response_code'] ?: '—' ?></td>
            <td><span class="badge badge-<?= $gl['status'] === 'success' ? 'approved' : 'rejected' ?>"><?= e($gl['status']) ?></span></td>
            <td style="font-size:10px;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-family:monospace;color:var(--text-muted)" title="<?= e($gl['url'] ?? '') ?>"><?= e($gl['url'] ?? '—') ?></td>
            <td class="text-muted" style="font-size:11px;white-space:nowrap"><?= timeAgo($gl['created_at']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>
</div>

<script>
function insertMacro(inputId, macro) {
  const el = document.getElementById(inputId);
  if (!el) return;
  const start = el.selectionStart ?? el.value.length;
  const end   = el.selectionEnd   ?? el.value.length;
  el.value = el.value.slice(0, start) + macro + el.value.slice(end);
  el.setSelectionRange(start + macro.length, start + macro.length);
  el.focus();
}
function testGlobalPostback() {
  const url = document.getElementById('globalPostbackUrlInput')?.value?.trim();
  if (!url) { alert('No global postback URL configured.'); return; }
  if (!confirm('This will fire the global postback URL with test/dummy values. Continue?')) return;
  fetch('?test_global_postback=1', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'csrf=<?= csrfToken() ?>'})
    .then(r=>r.json()).then(d=>{ alert(d.message || JSON.stringify(d)); location.reload(); })
    .catch(()=>alert('Test request failed.'));
}
</script>

<!-- Branding -->
<div class="tab-content" id="tab-branding">
  <div class="card">
    <div class="card-header"><span class="card-title">Branding & Logo</span></div>
    <div class="card-body">
      <div class="form-row">
        <div class="form-group">
          <label>Sidebar Logo</label>
          <?php if (s('logo_path')): ?><div style="margin-bottom:8px"><img src="<?= e(s('logo_path')) ?>" style="max-height:40px;border:1px solid var(--border);border-radius:4px;padding:4px;background:var(--bg-secondary)"></div><?php endif; ?>
          <input type="file" name="logo" class="form-control" accept="image/*">
          <small style="color:var(--text-muted);font-size:11px">PNG, JPG, SVG recommended. Shown in the sidebar.</small>
        </div>
        <div class="form-group">
          <label>Login Page Logo</label>
          <?php if (s('login_logo_path')): ?><div style="margin-bottom:8px"><img src="<?= e(s('login_logo_path')) ?>" style="max-height:60px;border:1px solid var(--border);border-radius:4px;padding:4px;background:var(--bg-secondary)"></div><?php endif; ?>
          <input type="file" name="login_logo" class="form-control" accept="image/*">
          <small style="color:var(--text-muted);font-size:11px">Shown on the login/register page.</small>
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Favicon</label>
          <?php if (s('favicon_path')): ?><div style="margin-bottom:8px"><img src="<?= e(s('favicon_path')) ?>" style="width:32px;height:32px;border:1px solid var(--border);border-radius:4px"></div><?php endif; ?>
          <input type="file" name="favicon" class="form-control" accept="image/*,.ico">
          <small style="color:var(--text-muted);font-size:11px">ICO, PNG recommended. 32×32 or 64×64.</small>
        </div>
        <div class="form-group">
          <label>Default UI Theme</label>
          <select name="default_theme" class="form-select">
            <option value="dark" <?= s('default_theme','dark')==='dark'?'selected':'' ?>>Dark (Default)</option>
            <option value="light" <?= s('default_theme','dark')==='light'?'selected':'' ?>>Light</option>
          </select>
          <small style="color:var(--text-muted);font-size:11px">Applied to new users. Individual users can change their own theme.</small>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Integrations -->
<div class="tab-content" id="tab-integrations">
  <div class="card">
    <div class="card-header"><span class="card-title">URL Shortener (shroo.link)</span></div>
    <div class="card-body">
      <div class="alert alert-info">
        <div>
          <strong>shroo.link Integration</strong><br>
          Get your API key at <strong>shroo.link/developers</strong> (or via your shroo.link account → Tools → API). Affiliates can then shorten their tracking links from the Offers, Smartlinks, and URL Shortener pages.
        </div>
      </div>
      <div class="form-group">
        <label>shroo.link API Key</label>
        <input type="text" name="shroolink_api_key" id="shroolinkKeyInput" class="form-control" value="<?= e(s('shroolink_api_key')) ?>" placeholder="Your shroo.link API bearer token">
        <small style="color:var(--text-muted);font-size:11px">Leave empty to disable URL shortening.</small>
      </div>
      <div class="form-group" style="margin-top:16px">
        <label>Telegram Bot Token (Manager Real-Time Alerts)</label>
        <input type="password" name="telegram_bot_token" class="form-control" value="<?= e(s('telegram_bot_token')) ?>" placeholder="123456789:AAH...">
        <small style="color:var(--text-muted);font-size:11px">Create a bot via @BotFather. Managers can enter their Telegram Chat ID in Profile to receive instant fraud, cap, and recruit alerts.</small>
      </div>
      <button type="button" class="btn btn-secondary btn-sm" id="testShortenerBtn">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
        Test Shortener
      </button>
      <div id="testShortenerResult" style="margin-top:10px;font-size:12px;font-family:monospace;white-space:pre-wrap;word-break:break-all"></div>
      <script>
        (function() {
          const btn = document.getElementById('testShortenerBtn');
          const out = document.getElementById('testShortenerResult');
          if (!btn) return;
          btn.addEventListener('click', async () => {
            const key = document.getElementById('shroolinkKeyInput').value.trim();
            if (!key) { out.innerHTML = '<span style="color:var(--red)">Enter an API key first and click Save Settings.</span>'; return; }
            btn.disabled = true; const orig = btn.innerHTML; btn.innerHTML = 'Testing…';
            out.innerHTML = '';
            try {
              const fd = new FormData();
              fd.append('csrf', <?= json_encode(csrfToken()) ?>);
              const res = await fetch('/admin/settings?ajax=test_shortener', { method: 'POST', body: fd, credentials: 'same-origin' });
              const txt = await res.text();
              let d; try { d = JSON.parse(txt); } catch (e) {
                out.innerHTML = '<span style="color:var(--red)">Non-JSON response (HTTP ' + res.status + '):</span>\n' + txt.substring(0, 500);
                return;
              }
              if (d.ok) {
                out.innerHTML = '<span style="color:var(--green)">✓ Success — short URL: ' + d.short + '</span>';
              } else {
                out.innerHTML = '<span style="color:var(--red)">✗ Failed</span>\n' + (d.error || 'Unknown error');
              }
            } catch (err) {
              out.innerHTML = '<span style="color:var(--red)">Network error: ' + err.message + '</span>';
            } finally { btn.disabled = false; btn.innerHTML = orig; }
          });
        })();
      </script>
    </div>
  </div>
  <div class="card" style="margin-top:16px">
    <div class="card-header"><span class="card-title">Fallback URL</span></div>
    <div class="card-body">
      <div class="form-group">
        <label>Global Fallback URL</label>
        <input type="url" name="fallback_url" class="form-control" value="<?= e(s('fallback_url')) ?>" placeholder="https://yoursite.com/">
        <small style="color:var(--text-muted);font-size:11px">Redirect here when no offers match the visitor (no geo match, no device match, caps reached, etc.).</small>
      </div>
    </div>
  </div>
</div>

<!-- Registration -->
<div class="tab-content" id="tab-registration">
  <div class="card">
    <div class="card-header"><span class="card-title">Registration Settings</span></div>
    <div class="card-body">
      <div class="form-row">
        <div class="form-group">
          <label class="form-check">
            <input type="checkbox" name="terms_required" <?= sChecked('terms_required') ?>>
            <div class="form-check-indicator"></div>
            <span class="form-check-label">Require Terms & Conditions agreement</span>
          </label>
        </div>
        <div class="form-group">
          <label class="form-check">
            <input type="checkbox" name="registration_email" <?= sChecked('registration_email') ?>>
            <div class="form-check-indicator"></div>
            <span class="form-check-label">Send welcome email on registration</span>
          </label>
        </div>
      </div>
      <div class="form-group">
        <label>Terms & Conditions Text</label>
        <textarea name="terms_and_conditions" class="form-control" rows="8" placeholder="Paste your terms and conditions here..."><?= e(s('terms_and_conditions')) ?></textarea>
        <small style="color:var(--text-muted);font-size:11px">Shown on the registration page. Leave empty to hide.</small>
      </div>
    </div>
  </div>
  <div class="card" style="margin-top:16px">
    <div class="card-header"><span class="card-title">Inactive / Pending Account Message</span></div>
    <div class="card-body">
      <div class="form-group">
        <label>Message shown when a pending/suspended/banned user tries to login</label>
        <textarea name="pending_account_message" class="form-control" rows="4" placeholder="Your account is currently inactive..."><?= e(s('pending_account_message', "Your account is currently inactive. Please contact support for activation.\nTelegram: @eliteali")) ?></textarea>
        <small style="color:var(--text-muted);font-size:11px">Supports line breaks. Shown as an alert on the login page.</small>
      </div>
      <p style="font-size:12px;color:var(--text-muted)">
        Tip: To manage registration questions (custom form fields), go to
        <a href="/admin/reg-questions" style="color:var(--purple-light)">Registration Questions</a>.
      </p>
    </div>
  </div>
</div>

<!-- Security -->
<div class="tab-content" id="tab-security">
  <div class="card">
    <div class="card-header"><span class="card-title">Cloudflare Turnstile CAPTCHA</span></div>
    <div class="card-body">
      <div class="form-group">
        <label class="form-check">
          <input type="checkbox" name="turnstile_enabled" <?= sChecked('turnstile_enabled') ?>>
          <div class="form-check-indicator"></div>
          <span class="form-check-label">Enable Turnstile CAPTCHA on login &amp; registration</span>
        </label>
        <small style="color:var(--text-muted);font-size:11px;display:block;margin-top:6px">Get your keys from the <a href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank" style="color:var(--purple-light)">Cloudflare Dashboard</a>.</small>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Turnstile Site Key</label>
          <input type="text" name="turnstile_site_key" class="form-control" value="<?= e(s('turnstile_site_key')) ?>" placeholder="0x4AAAAAAA...">
        </div>
        <div class="form-group">
          <label>Turnstile Secret Key</label>
          <input type="text" name="turnstile_secret_key" class="form-control" value="<?= e(s('turnstile_secret_key')) ?>" placeholder="0x4AAAAAAA...">
        </div>
      </div>
    </div>
  </div>
  <div class="card" style="margin-top:16px">
    <div class="card-header"><span class="card-title">Email Verification & Two-Factor Auth</span></div>
    <div class="card-body">
      <div class="form-row">
        <div class="form-group">
          <label class="form-check">
            <input type="checkbox" name="email_verification_required" <?= sChecked('email_verification_required') ?>>
            <div class="form-check-indicator"></div>
            <span class="form-check-label">Require email verification on registration</span>
          </label>
          <small style="color:var(--text-muted);font-size:11px;display:block;margin-top:4px">New users must click the verification link before they can log in. Requires SMTP configured.</small>
        </div>
        <div class="form-group">
          <label class="form-check">
            <input type="checkbox" name="two_fa_optional" <?= sChecked('two_fa_optional') ?>>
            <div class="form-check-indicator"></div>
            <span class="form-check-label">Allow affiliates to set up 2FA (optional)</span>
          </label>
          <small style="color:var(--text-muted);font-size:11px;display:block;margin-top:4px">Enables the Security page in the affiliate panel where they can configure TOTP 2FA.</small>
        </div>
      </div>
      <hr style="border-color:var(--border);margin:16px 0">
      <h4 style="font-size:13px;font-weight:700;margin-bottom:10px">Enterprise Mandatory 2FA Enforcement &amp; Prepaid Wallet Billing</h4>
      <div class="form-row">
        <div class="form-group">
          <label class="form-check">
            <input type="checkbox" name="enforce_2fa_admin" <?= s('enforce_2fa_admin', '1') === '1' ? 'checked' : '' ?>>
            <div class="form-check-indicator"></div>
            <span class="form-check-label">Mandatory 2FA for Admins (Recommended)</span>
          </label>
        </div>
        <div class="form-group">
          <label class="form-check">
            <input type="checkbox" name="enforce_2fa_manager" <?= sChecked('enforce_2fa_manager') ?>>
            <div class="form-check-indicator"></div>
            <span class="form-check-label">Mandatory 2FA for Managers</span>
          </label>
        </div>
        <div class="form-group">
          <label class="form-check">
            <input type="checkbox" name="enforce_2fa_advertiser" <?= sChecked('enforce_2fa_advertiser') ?>>
            <div class="form-check-indicator"></div>
            <span class="form-check-label">Mandatory 2FA for Advertisers</span>
          </label>
        </div>
        <div class="form-group">
          <label class="form-check">
            <input type="checkbox" name="enforce_2fa_affiliate" <?= sChecked('enforce_2fa_affiliate') ?>>
            <div class="form-check-indicator"></div>
            <span class="form-check-label">Mandatory 2FA for Affiliates</span>
          </label>
        </div>
      </div>
      <div class="form-group" style="margin-top:10px">
        <label class="form-check">
          <input type="checkbox" name="advertiser_wallet_billing" <?= sChecked('advertiser_wallet_billing') ?>>
          <div class="form-check-indicator"></div>
          <span class="form-check-label">Enable Automatic Advertiser Prepaid Wallet Billing on Conversions</span>
        </label>
        <small style="color:var(--text-muted);font-size:11px;display:block;margin-top:4px">When enabled, approved conversions automatically debit the advertiser's prepaid wallet and auto-pause offers at $0.00 balance.</small>
      </div>
    </div>
  </div>
</div>

<!-- Footer -->
<div class="tab-content" id="tab-footer">
  <div class="card">
    <div class="card-header"><span class="card-title">Footer — Brand Column</span></div>
    <div class="card-body">
      <div class="form-group">
        <label>Description Text</label>
        <textarea name="footer_desc" class="form-control" rows="3" placeholder="Global performance & affiliate network..."><?= e(s('footer_desc', 'Global performance & affiliate network. Connecting top advertisers with the world\'s best affiliates since 2023.')) ?></textarea>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Telegram Social URL</label>
          <input type="url" name="footer_social_telegram" class="form-control" value="<?= e(s('footer_social_telegram', 'https://t.me/contotis')) ?>" placeholder="https://t.me/contotis">
        </div>
        <div class="form-group">
          <label>LinkedIn Social URL</label>
          <input type="url" name="footer_social_linkedin" class="form-control" value="<?= e(s('footer_social_linkedin', '#')) ?>" placeholder="https://linkedin.com/company/eliteali">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Twitter / X Social URL</label>
          <input type="url" name="footer_social_twitter" class="form-control" value="<?= e(s('footer_social_twitter', '#')) ?>" placeholder="https://x.com/eliteali">
        </div>
        <div class="form-group">
          <label>Facebook Social URL</label>
          <input type="url" name="footer_social_facebook" class="form-control" value="<?= e(s('footer_social_facebook', '#')) ?>" placeholder="https://facebook.com/eliteali">
        </div>
      </div>
    </div>
  </div>
  <div class="card" style="margin-top:16px">
    <div class="card-header"><span class="card-title">Footer — Contact Column</span></div>
    <div class="card-body">
      <div class="form-row">
        <div class="form-group">
          <label>Contact Email</label>
          <input type="email" name="footer_contact_email" class="form-control" value="<?= e(s('footer_contact_email')) ?>" placeholder="support@eliteali.com">
          <small style="color:var(--text-muted);font-size:11px">Leave empty to auto-generate from site name.</small>
        </div>
        <div class="form-group">
          <label>Telegram Handle</label>
          <input type="text" name="footer_contact_telegram" class="form-control" value="<?= e(s('footer_contact_telegram', '@contotis')) ?>" placeholder="@contotis">
          <small style="color:var(--text-muted);font-size:11px">Leave empty to auto-generate from site name.</small>
        </div>
      </div>
      <div class="form-group">
        <label>Location</label>
        <input type="text" name="footer_contact_location" class="form-control" value="<?= e(s('footer_contact_location', 'London, England')) ?>" placeholder="London, England">
      </div>
    </div>
  </div>
  <div class="card" style="margin-top:16px">
    <div class="card-header"><span class="card-title">Footer — Navigation Links</span></div>
    <div class="card-body">
      <div class="form-row">
        <div class="form-group">
          <label>Platform Links</label>
          <textarea name="footer_platform_links" class="form-control" rows="7" placeholder="Sign Up|/register&#10;Login|/login&#10;Features|#features"><?= e(s('footer_platform_links', "Sign Up|/register\nLogin|/login\nFeatures|#features\nHow It Works|#how-it-works\nPayments|#payments")) ?></textarea>
          <small style="color:var(--text-muted);font-size:11px">One link per line in format: <code>Label|URL</code></small>
        </div>
        <div class="form-group">
          <label>Verticals Links</label>
          <textarea name="footer_verticals_links" class="form-control" rows="7" placeholder="Dating CPA|#&#10;Casino iGaming|#"><?= e(s('footer_verticals_links', "Dating CPA|#\nCasino iGaming|#\nFinance Offers|#\nSOI / DOI Flows|#\nNutra & Health|#")) ?></textarea>
          <small style="color:var(--text-muted);font-size:11px">One link per line in format: <code>Label|URL</code></small>
        </div>
      </div>
    </div>
  </div>
  <div class="card" style="margin-top:16px">
    <div class="card-header"><span class="card-title">Footer — Bottom Bar</span></div>
    <div class="card-body">
      <div class="form-row">
        <div class="form-group">
          <label>Copyright Text</label>
          <input type="text" name="footer_copyright" class="form-control" value="<?= e(s('footer_copyright')) ?>" placeholder="EdgeSoft Ltd. All Rights Reserved. | eliteali.com CPA Affiliate Network">
          <small style="color:var(--text-muted);font-size:11px">Leave empty for default. Year and site name are prepended automatically.</small>
        </div>
        <div class="form-group">
          <label>Powered By Text</label>
          <input type="text" name="footer_powered_by" class="form-control" value="<?= e(s('footer_powered_by', 'Powered by EdgeSoft Ltd')) ?>" placeholder="Powered by EdgeSoft Ltd">
          <small style="color:var(--text-muted);font-size:11px">Leave empty to hide.</small>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Landing Page Top Campaigns -->
<div class="tab-content" id="tab-landing-campaigns">
  <div class="card" style="margin-bottom:20px">
    <div class="card-header"><span class="card-title">🏆 Landing Page — Top Campaigns</span></div>
    <div class="card-body">
      <p style="font-size:13px;color:var(--text-muted);margin-bottom:16px">
        These campaigns are displayed in the <strong>"Top Campaigns"</strong> list on the public landing page (both in the hero dashboard and the "Track Every Dollar" showcase section).
        Enter one campaign per line using the format: <code>Campaign Name | Payout | Status</code><br>
        <small style="color:var(--text-muted)">Status can be: <strong>active</strong> or <strong>pending</strong>. Example: <code>Dating SOI — US | $9.00 | active</code></small>
      </p>
      <div class="form-group">
        <label>Top Campaigns (one per line)</label>
        <textarea name="landing_top_campaigns" class="form-control" rows="8" placeholder="Dating SOI — US | $9.00 | active&#10;Casino CPA — EU | $42.00 | active&#10;Finance CPL — UK | $18.00 | pending"><?= e(s('landing_top_campaigns', "Dating SOI — US | \$9.00 | active\nCasino CPA — EU | \$42.00 | active\nFinance CPL — UK | \$18.00 | pending")) ?></textarea>
        <small style="font-size:11px;color:var(--text-muted)">Format: Name | Payout | Status (active/pending). Max 6 campaigns recommended for best display.</small>
      </div>
      <div style="background:rgba(16,185,129,.08);border:1px solid rgba(16,185,129,.2);border-radius:8px;padding:12px 16px;font-size:12px;margin-top:10px">
        <strong style="color:var(--green)">Live Preview</strong> — After saving, refresh the landing page to see your campaigns listed in both the hero mockup and the "Track Every Dollar" section.
      </div>
    </div>
  </div>
</div>

</div><!-- tabs-container -->

<div id="saveStatusBar" style="margin-top:20px;padding:14px 18px;border-radius:8px;display:none;font-size:14px;font-weight:500"></div>

<div style="margin-top:14px;display:flex;gap:10px;align-items:center">
  <!-- type="button" — we handle click via JS so native form submit can't interfere -->
  <button type="button" id="saveSettingsBtn" class="btn btn-primary btn-lg">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21H5a2 2 0 01-2-2V5a2 2 0 012-2h11l5 5v11a2 2 0 01-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
    Save Settings
  </button>
  <span id="saveStatus" style="font-size:13px;font-weight:500"></span>
</div>
</form>

<script>
(function() {
  console.log('[settings] save handler init');
  const form   = document.getElementById('settingsForm');
  const btn    = document.getElementById('saveSettingsBtn');
  const status = document.getElementById('saveStatus');
  const bar    = document.getElementById('saveStatusBar');

  if (!btn) { console.error('[settings] saveSettingsBtn not found'); return; }
  if (!form) { console.error('[settings] settingsForm not found'); return; }

  function showBar(type, html) {
    bar.style.display = 'block';
    bar.innerHTML = html;
    if (type === 'ok') {
      bar.style.background = 'rgba(16,185,129,.12)';
      bar.style.borderLeft = '4px solid var(--green)';
      bar.style.color = 'var(--green)';
    } else {
      bar.style.background = 'rgba(239,68,68,.12)';
      bar.style.borderLeft = '4px solid var(--red)';
      bar.style.color = 'var(--red)';
    }
  }

  // Direct click handler on the button — no form submit involved
  btn.addEventListener('click', async function(ev) {
    console.log('[settings] save clicked');
    ev.preventDefault();
    ev.stopPropagation();

    btn.disabled = true;
    const orig = btn.innerHTML;
    btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="animation:spin 1s linear infinite"><circle cx="12" cy="12" r="10" stroke-dasharray="40 60"/></svg> Saving…';
    status.textContent = 'Saving…';
    status.style.color = 'var(--text-muted)';
    bar.style.display = 'none';

    // Collect form data (skip files; they go through separate upload)
    const fd = new FormData();
    let fieldCount = 0;
    form.querySelectorAll('input, select, textarea').forEach(el => {
      if (!el.name) return;
      if (el.type === 'file' || el.type === 'submit' || el.type === 'button') return;
      if (el.type === 'checkbox') { if (el.checked) { fd.append(el.name, '1'); fieldCount++; } return; }
      if (el.type === 'radio')    { if (el.checked) { fd.append(el.name, el.value); fieldCount++; } return; }
      fd.append(el.name, el.value);
      fieldCount++;
    });
    console.log('[settings] sending', fieldCount, 'fields to /admin/settings?ajax=save');

    try {
      const res = await fetch('/admin/settings?ajax=save', {
        method: 'POST', body: fd, credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
      });
      console.log('[settings] response status', res.status);
      const txt = await res.text();
      console.log('[settings] raw response', txt.substring(0, 500));
      let data;
      try { data = JSON.parse(txt); }
      catch (parseErr) {
        showBar('err', '✗ Server returned non-JSON (HTTP ' + res.status + '). First 200 chars:<br><pre style="white-space:pre-wrap;font-size:11px;margin:8px 0 0;background:rgba(0,0,0,.1);padding:8px;border-radius:4px">' + txt.substring(0, 400).replace(/[<>&]/g, c => ({'<':'&lt;','>':'&gt;','&':'&amp;'}[c])) + '</pre>');
        status.textContent = '';
        return;
      }
      if (data.ok) {
        showBar('ok', '✓ Settings saved successfully — ' + data.saved + ' field' + (data.saved===1?'':'s') + ' updated at ' + data.time);
        status.textContent = '';
        setTimeout(() => { bar.style.display = 'none'; }, 8000);
      } else {
        showBar('err', '✗ ' + (data.error || 'Save failed'));
        status.textContent = '';
      }
    } catch (err) {
      console.error('[settings] fetch failed', err);
      showBar('err', '✗ Network error: ' + err.message + ' — check the Network tab in DevTools for the actual request.');
      status.textContent = '';
    } finally {
      btn.disabled = false;
      btn.innerHTML = orig;
    }
  });

  // Block any accidental native form submit
  form.addEventListener('submit', function(e) {
    e.preventDefault();
    console.log('[settings] form submit intercepted — clicking save button instead');
    btn.click();
  });

  // Inline file uploads — fire on file selection, no Save click needed
  document.querySelectorAll('input[type=file][name]').forEach(input => {
    if (!['logo','login_logo','favicon'].includes(input.name)) return;
    input.addEventListener('change', async function() {
      if (!this.files || !this.files[0]) return;
      const fd = new FormData();
      fd.append('csrf', <?= json_encode(csrfToken()) ?>);
      fd.append('file_key', this.name);
      fd.append(this.name, this.files[0]);
      status.textContent = 'Uploading ' + this.name + '…';
      status.style.color = 'var(--text-muted)';
      try {
        const res = await fetch('/admin/settings?ajax=upload', { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (data.ok) {
          showBar('ok', '✓ ' + this.name + ' uploaded successfully. Refresh the page to see the preview.');
          status.textContent = '';
        } else {
          showBar('err', '✗ Upload failed: ' + (data.error || 'unknown'));
          status.textContent = '';
        }
      } catch (err) {
        showBar('err', '✗ Upload error: ' + err.message);
        status.textContent = '';
      }
    });
  });

  console.log('[settings] handlers attached — ready');
})();
</script>

<style>
@keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
</style>

