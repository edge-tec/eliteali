<?php
/**
 * eliteali.com — JSON Auto-Installer
 * ================================
 * CLI:  php install/auto_install.php [--config=path/to/install.json]
 * Web:  Visit /install/auto_install.php in your browser
 *
 * The installer reads install.json, validates all fields,
 * creates the database, runs migrations, creates the admin
 * user, writes config.php, and locks installation.
 */

define('INSTALLER_VERSION', '2.0');
define('ROOT', dirname(__DIR__));
define('IS_CLI', PHP_SAPI === 'cli');

// ── Bootstrap ──────────────────────────────────────────────────────────────

error_reporting(E_ALL);
ini_set('display_errors', IS_CLI ? '1' : '0');
set_time_limit(120);

// Load JSON config path
$jsonPath = ROOT . '/install/install.json';
if (IS_CLI) {
    $args = getopt('', ['config:', 'help', 'check', 'dry-run', 'force']);
    if (isset($args['help'])) { showCliHelp(); exit(0); }
    if (isset($args['config'])) $jsonPath = $args['config'];
    $dryRun  = isset($args['dry-run']);
    $force   = isset($args['force']);
    $checkOnly = isset($args['check']);
    runCLI($jsonPath, $dryRun, $force, $checkOnly);
} else {
    runWeb($jsonPath);
}

// ══════════════════════════════════════════════════════════════════════════
// CLI MODE
// ══════════════════════════════════════════════════════════════════════════

function runCLI(string $jsonPath, bool $dryRun, bool $force, bool $checkOnly): void {
    $log = new Logger(true);
    $log->header("eliteali.com Auto-Installer v" . INSTALLER_VERSION);

    // Load & validate JSON
    $cfg = loadAndValidateJson($jsonPath, $log);
    if (!$cfg) exit(1);

    // System checks
    $checks = runSystemChecks($cfg);
    printChecks($checks, $log);
    $failed = array_filter($checks, fn($c) => $c['required'] && !$c['pass']);
    if (!empty($failed)) { $log->error("Fix failed requirements before continuing."); exit(1); }
    if ($checkOnly) { $log->success("All checks passed."); exit(0); }

    // Guard against re-install
    if (file_exists(ROOT . '/install/installed.lock') && !$force) {
        $log->warn("Already installed! Use --force to reinstall (will wipe DB).");
        exit(1);
    }

    if ($dryRun) { $log->warn("DRY RUN — no changes will be made."); exit(0); }

    // Install
    $installer = new Installer($cfg, $log);
    $result    = $installer->run();

    if ($result['success']) {
        $log->header("Installation Complete!");
        $log->success("Site URL   : " . $cfg['site']['url']);
        $log->success("Admin Email: " . $cfg['admin']['email']);
        $log->success("Admin Pass : " . $cfg['admin']['password']);
        $log->info("Login at: " . $cfg['site']['url'] . "/");
        $log->warn("SECURITY: Delete or restrict /install/ directory!");
        exit(0);
    } else {
        $log->error("Installation failed: " . $result['error']);
        exit(1);
    }
}

function printChecks(array $checks, Logger $log): void {
    $log->section("System Requirements");
    foreach ($checks as $c) {
        $icon = $c['pass'] ? '✓' : ($c['required'] ? '✗' : '⚠');
        $method = $c['pass'] ? 'success' : ($c['required'] ? 'error' : 'warn');
        $log->$method(sprintf("  %s  %s", $icon, $c['label']));
        if (!$c['pass'] && isset($c['hint'])) $log->info("     → " . $c['hint']);
    }
}

function showCliHelp(): void {
    echo <<<HELP
eliteali.com Auto-Installer v2.0

USAGE:
  php install/auto_install.php [OPTIONS]

OPTIONS:
  --config=FILE    Path to JSON config (default: install/install.json)
  --check          Run system checks only, do not install
  --dry-run        Parse and validate config without writing anything
  --force          Reinstall even if already installed
  --help           Show this help

EXAMPLES:
  php install/auto_install.php
  php install/auto_install.php --config=/path/to/my-config.json
  php install/auto_install.php --check
  php install/auto_install.php --force --config=prod.json

HELP;
}

// ══════════════════════════════════════════════════════════════════════════
// WEB MODE
// ══════════════════════════════════════════════════════════════════════════

function runWeb(string $defaultJsonPath): void {
    $installed = file_exists(ROOT . '/install/installed.lock');
    if (!$installed && file_exists(ROOT . '/config.php')) {
        $cfgSrc = (string)@file_get_contents(ROOT . '/config.php');
        if (preg_match("/define\s*\(\s*['\"]INSTALLED['\"]\s*,\s*true\s*\)/i", $cfgSrc)) {
            $installed = true;
        }
    }
    if ($installed) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit('eliteali.com is already installed. Web auto-installer is permanently locked.');
    }

    $action    = $_POST['action'] ?? $_GET['action'] ?? '';
    $result    = null;
    $jsonRaw   = '';
    $checks    = [];

    // Load default JSON for display
    if (file_exists($defaultJsonPath)) {
        $jsonRaw = file_get_contents($defaultJsonPath);
    }

    // Handle AJAX / form actions
    if ($action === 'check') {
        header('Content-Type: application/json');
        $json = $_POST['json'] ?? '';
        $cfg  = json_decode($json, true);
        if (!$cfg) { echo json_encode(['error' => 'Invalid JSON: ' . json_last_error_msg()]); exit; }
        $checks = runSystemChecks($cfg);
        echo json_encode(['checks' => $checks, 'allPassed' => empty(array_filter($checks, fn($c) => $c['required'] && !$c['pass']))]);
        exit;
    }

    if ($action === 'install') {
        header('Content-Type: application/json');
        $json = $_POST['json'] ?? '';
        $cfg  = json_decode($json, true);
        if (!$cfg) { echo json_encode(['success' => false, 'error' => 'Invalid JSON']); exit; }
        $log       = new Logger(false);
        $installer = new Installer($cfg, $log);
        $res       = $installer->run();
        $res['log'] = $log->getBuffer();
        echo json_encode($res);
        exit;
    }

    if ($action === 'validate_json') {
        header('Content-Type: application/json');
        $json = $_POST['json'] ?? '';
        $cfg  = json_decode($json, true);
        if (!$cfg) { echo json_encode(['valid' => false, 'error' => json_last_error_msg()]); exit; }
        $log    = new Logger(false);
        $errors = validateConfig($cfg, $log);
        echo json_encode(['valid' => empty($errors), 'errors' => $errors]);
        exit;
    }

    if ($action === 'download_json') {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="install.json"');
        $parsed = json_decode((string)($_POST['json'] ?? $jsonRaw), true);
        echo json_encode(is_array($parsed) ? $parsed : [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    renderWebUI($jsonRaw, $installed, $defaultJsonPath);
}

function renderWebUI(string $jsonRaw, bool $installed, string $jsonPath): void {
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>eliteali.com — Auto-Installer</title>
<style>
  *{box-sizing:border-box;margin:0;padding:0}
  :root{
    --bg:#0d1117;--bg2:#161b27;--bg3:#1a2035;
    --border:#1e2a3a;--border2:#243047;
    --text:#f1f5f9;--muted:#94a3b8;--dim:#475569;
    --purple:#7c3aed;--purple-l:#a78bfa;
    --cyan:#06b6d4;--green:#10b981;--red:#ef4444;--yellow:#f59e0b;
    --grad:linear-gradient(135deg,#7c3aed,#06b6d4);
    --r:12px;--r-sm:8px;
  }
  html{scroll-behavior:smooth}
  body{font-family:'Inter',-apple-system,sans-serif;background:var(--bg);color:var(--text);min-height:100vh;font-size:14px;line-height:1.6}
  @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap');

  /* Layout */
  .wrapper{display:grid;grid-template-columns:380px 1fr;min-height:100vh;gap:0}
  @media(max-width:900px){.wrapper{grid-template-columns:1fr}}

  /* Left Panel */
  .left-panel{background:var(--bg2);border-right:1px solid var(--border);display:flex;flex-direction:column;position:sticky;top:0;height:100vh;overflow-y:auto}
  .left-header{padding:28px 24px 20px;border-bottom:1px solid var(--border)}
  .logo{font-size:26px;font-weight:800;background:var(--grad);-webkit-background-clip:text;-webkit-text-fill-color:transparent;letter-spacing:-1px}
  .logo-sub{font-size:12px;color:var(--dim);margin-top:2px}
  .panel-section{padding:20px 24px;border-bottom:1px solid var(--border)}
  .section-label{font-size:10px;font-weight:700;color:var(--dim);text-transform:uppercase;letter-spacing:1px;margin-bottom:14px}

  /* Steps */
  .steps{display:flex;flex-direction:column;gap:0}
  .step-row{display:flex;align-items:center;gap:12px;padding:10px 0;cursor:pointer;transition:.2s}
  .step-row:hover .step-label{color:var(--text)}
  .step-num{width:28px;height:28px;border-radius:50%;border:2px solid var(--border2);color:var(--dim);font-size:12px;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0;transition:.2s}
  .step-num.active{background:var(--grad);border-color:transparent;color:#fff}
  .step-num.done{background:var(--green);border-color:transparent;color:#fff}
  .step-num.error{background:var(--red);border-color:transparent;color:#fff}
  .step-connector{width:2px;height:16px;background:var(--border);margin-left:13px;margin-top:-4px;margin-bottom:-4px}
  .step-connector.done{background:var(--green)}
  .step-label{font-size:13px;color:var(--muted);font-weight:500;transition:.2s}
  .step-label.active{color:var(--text);font-weight:600}
  .step-label.done{color:var(--green)}
  .step-label.error{color:var(--red)}

  /* System Checks */
  .check-list{display:flex;flex-direction:column;gap:6px}
  .check-row{display:flex;align-items:center;justify-content:space-between;padding:8px 10px;border-radius:6px;background:var(--bg);font-size:12px}
  .check-name{color:var(--muted)}
  .check-badge{font-size:10px;font-weight:700;padding:2px 8px;border-radius:20px}
  .check-badge.ok{background:rgba(16,185,129,.15);color:var(--green)}
  .check-badge.fail{background:rgba(239,68,68,.15);color:var(--red)}
  .check-badge.warn{background:rgba(245,158,11,.15);color:var(--yellow)}
  .check-badge.loading{background:rgba(100,116,139,.15);color:var(--muted)}

  /* Right Panel */
  .right-panel{padding:32px;overflow-y:auto}
  .panel-title{font-size:22px;font-weight:800;margin-bottom:4px}
  .panel-sub{font-size:13px;color:var(--muted);margin-bottom:28px}

  /* Card */
  .card{background:var(--bg2);border:1px solid var(--border);border-radius:var(--r);overflow:hidden;margin-bottom:20px}
  .card-head{padding:14px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between}
  .card-title{font-size:14px;font-weight:600}
  .card-body{padding:20px}

  /* Form */
  .field{margin-bottom:16px}
  .field label{display:block;font-size:12px;font-weight:500;color:var(--muted);margin-bottom:6px}
  .field label span{color:var(--red)}
  .input,.select,.textarea{width:100%;background:#0d1117;border:1px solid var(--border);border-radius:var(--r-sm);padding:9px 13px;color:var(--text);font-size:13px;outline:none;transition:.15s;font-family:inherit}
  .input:focus,.select:focus,.textarea:focus{border-color:var(--purple);box-shadow:0 0 0 3px rgba(124,58,237,.12)}
  .input.err{border-color:var(--red)}
  .input::placeholder{color:var(--dim)}
  .row-2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
  .row-3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px}
  .hint{font-size:11px;color:var(--dim);margin-top:5px}

  /* JSON editor */
  .json-area{background:#0a0e17;border:1px solid var(--border);border-radius:var(--r-sm);padding:16px;font-family:'Fira Code',monospace;font-size:12px;color:#a9b7d0;min-height:380px;resize:vertical;width:100%;outline:none;transition:.15s;line-height:1.7;tab-size:2}
  .json-area:focus{border-color:var(--purple);box-shadow:0 0 0 3px rgba(124,58,237,.1)}
  .json-area.err{border-color:var(--red)}
  .json-area.ok{border-color:var(--green)}

  /* Tabs */
  .tab-bar{display:flex;gap:4px;margin-bottom:20px;border-bottom:1px solid var(--border)}
  .tab{padding:10px 18px;font-size:13px;font-weight:500;color:var(--muted);cursor:pointer;border:none;background:none;border-bottom:2px solid transparent;margin-bottom:-1px;transition:.15s;font-family:inherit}
  .tab:hover{color:var(--text)}
  .tab.active{color:var(--purple-l);border-bottom-color:var(--purple)}
  .tab-panel{display:none}.tab-panel.active{display:block}

  /* Buttons */
  .btn{display:inline-flex;align-items:center;gap:6px;padding:10px 20px;border:none;border-radius:var(--r-sm);font-size:13px;font-weight:600;cursor:pointer;transition:.2s;font-family:inherit;white-space:nowrap}
  .btn-primary{background:var(--grad);color:#fff}
  .btn-primary:hover{opacity:.88;transform:translateY(-1px);box-shadow:0 4px 16px rgba(124,58,237,.3)}
  .btn-secondary{background:var(--bg3);color:var(--muted);border:1px solid var(--border)}
  .btn-secondary:hover{color:var(--text);border-color:var(--border2)}
  .btn-success{background:rgba(16,185,129,.15);color:var(--green);border:1px solid rgba(16,185,129,.25)}
  .btn-success:hover{background:rgba(16,185,129,.25)}
  .btn-danger{background:rgba(239,68,68,.15);color:var(--red);border:1px solid rgba(239,68,68,.25)}
  .btn-danger:hover{background:rgba(239,68,68,.25)}
  .btn-sm{padding:6px 12px;font-size:12px}
  .btn:disabled{opacity:.45;cursor:not-allowed;transform:none}
  .btn-group{display:flex;gap:8px;flex-wrap:wrap}

  /* Toggle */
  .toggle-wrap{display:flex;align-items:center;gap:10px;cursor:pointer}
  .toggle{width:36px;height:20px;background:var(--border2);border-radius:10px;position:relative;transition:.2s;flex-shrink:0}
  .toggle::after{content:'';position:absolute;top:3px;left:3px;width:14px;height:14px;border-radius:50%;background:#fff;transition:.2s}
  .toggle.on{background:var(--purple)}
  .toggle.on::after{left:19px}
  .toggle-label{font-size:13px;color:var(--muted)}

  /* Alert */
  .alert{padding:12px 16px;border-radius:var(--r-sm);font-size:13px;display:flex;align-items:flex-start;gap:10px;margin-bottom:16px}
  .alert-success{background:rgba(16,185,129,.08);border:1px solid rgba(16,185,129,.2);color:var(--green)}
  .alert-danger{background:rgba(239,68,68,.08);border:1px solid rgba(239,68,68,.2);color:var(--red)}
  .alert-warning{background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.2);color:var(--yellow)}
  .alert-info{background:rgba(6,182,212,.08);border:1px solid rgba(6,182,212,.2);color:var(--cyan)}

  /* Progress */
  .prog-bar{height:4px;background:var(--border);border-radius:2px;margin-bottom:4px;overflow:hidden}
  .prog-fill{height:100%;background:var(--grad);border-radius:2px;transition:width .4s ease;width:0%}

  /* Log output */
  .log-box{background:#050810;border:1px solid var(--border);border-radius:var(--r-sm);padding:16px;font-family:'Fira Code',monospace;font-size:12px;max-height:320px;overflow-y:auto;line-height:1.8}
  .log-line{display:block}
  .log-line.info{color:#64748b}
  .log-line.success{color:var(--green)}
  .log-line.error{color:var(--red)}
  .log-line.warn{color:var(--yellow)}
  .log-line.head{color:var(--purple-l);font-weight:700}

  /* Result overlay */
  .result-overlay{position:fixed;inset:0;background:rgba(0,0,0,.8);backdrop-filter:blur(6px);display:none;align-items:center;justify-content:center;z-index:999;padding:24px}
  .result-overlay.show{display:flex}
  .result-card{background:var(--bg2);border:1px solid var(--border2);border-radius:20px;padding:40px;max-width:500px;width:100%;text-align:center;box-shadow:0 40px 80px rgba(0,0,0,.6)}
  .result-icon{width:72px;height:72px;margin:0 auto 20px;border-radius:50%}
  .result-title{font-size:22px;font-weight:800;margin-bottom:8px}
  .result-sub{color:var(--muted);font-size:13px;margin-bottom:20px}
  .result-details{background:#0d1117;border-radius:var(--r-sm);padding:14px;text-align:left;margin-bottom:20px}
  .result-detail-row{display:flex;justify-content:space-between;font-size:12px;padding:4px 0;border-bottom:1px solid var(--border)}
  .result-detail-row:last-child{border:none}
  .result-detail-label{color:var(--dim)}
  .result-detail-val{color:var(--text);font-family:monospace}

  /* Installed banner */
  .installed-banner{background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.3);border-radius:var(--r-sm);padding:14px 18px;display:flex;align-items:center;gap:10px;margin-bottom:20px}

  /* Animations */
  @keyframes spin{to{transform:rotate(360deg)}}
  @keyframes fadeUp{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:none}}
  @keyframes pulse{0%,100%{opacity:1}50%{opacity:.5}}
  .spin{animation:spin .7s linear infinite}
  .fade-up{animation:fadeUp .35s ease}
  .pulsing{animation:pulse 1.5s ease-in-out infinite}
</style>
</head>
<body>
<div class="wrapper">

<!-- ── LEFT PANEL ── -->
<aside class="left-panel">
  <div class="left-header">
    <div class="logo">eliteali.com</div>
    <div class="logo-sub">JSON Auto-Installer v<?= INSTALLER_VERSION ?></div>
  </div>

  <!-- Steps -->
  <div class="panel-section">
    <div class="section-label">Install Steps</div>
    <div class="steps" id="stepList">
      <?php
      $steps = [
        ['Configure JSON', 'Edit your install.json settings'],
        ['Validate Config', 'Check JSON is valid and complete'],
        ['System Checks', 'Verify server requirements'],
        ['Run Installer', 'Install database & create admin'],
        ['Complete', 'Platform ready to use'],
      ];
      foreach ($steps as $i => [$label, $hint]) {
        $num = $i + 1;
        echo "<div class='step-row' onclick='jumpStep($i)' title='$hint'>";
        echo "<div class='step-num' id='sn$i'>$num</div>";
        echo "<div class='step-label' id='sl$i'>$label</div>";
        echo "</div>";
        if ($i < count($steps) - 1) echo "<div class='step-connector' id='sc$i'></div>";
      }
      ?>
    </div>
  </div>

  <!-- System Checks -->
  <div class="panel-section" style="flex:1">
    <div class="section-label">System Requirements</div>
    <div class="check-list" id="checkList">
      <?php
      $quickChecks = [
        'PHP ≥ 7.4' => version_compare(PHP_VERSION, '7.4.0', '>='),
        'pdo_mysql' => extension_loaded('pdo_mysql'),
        'cURL' => extension_loaded('curl'),
        'OpenSSL' => extension_loaded('openssl'),
        'mbstring' => extension_loaded('mbstring'),
        'json' => extension_loaded('json'),
        'Config writable' => is_writable(ROOT),
        'Uploads writable' => is_writable(ROOT . '/uploads'),
      ];
      foreach ($quickChecks as $label => $ok) {
        $cls = $ok ? 'ok' : 'fail';
        $txt = $ok ? 'OK' : 'FAIL';
        echo "<div class='check-row'><span class='check-name'>$label</span><span class='check-badge $cls'>$txt</span></div>";
      }
      ?>
    </div>
  </div>

  <!-- CLI Info -->
  <div class="panel-section">
    <div class="section-label">CLI Usage</div>
    <div style="background:#050810;border-radius:6px;padding:12px;font-family:monospace;font-size:11px;color:#64748b;line-height:1.9">
      <span style="color:#10b981">$</span> php install/auto_install.php<br>
      <span style="color:#10b981">$</span> php install/auto_install.php --check<br>
      <span style="color:#10b981">$</span> php install/auto_install.php --dry-run<br>
      <span style="color:#10b981">$</span> php install/auto_install.php --force<br>
      <span style="color:#10b981">$</span> php ... --config=prod.json
    </div>
  </div>
</aside>

<!-- ── RIGHT PANEL ── -->
<main class="right-panel">
  <div style="max-width:860px">

    <div class="panel-title">JSON Auto-Installer</div>
    <p class="panel-sub">Configure your installation below — edit the JSON directly or use the form fields. Then run the installer.</p>

    <?php if ($installed): ?>
    <div class="installed-banner">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color:var(--yellow);flex-shrink:0"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
      <div>
        <strong>Already Installed</strong> — eliteali.com is already set up on this server.
        Enable <em>Force Reinstall</em> below to overwrite (warning: this resets the database!).
      </div>
    </div>
    <?php endif; ?>

    <!-- Tabs -->
    <div class="tab-bar">
      <button class="tab active" onclick="switchTab('form',this)">Form Builder</button>
      <button class="tab" onclick="switchTab('json',this)">JSON Editor</button>
      <button class="tab" onclick="switchTab('docs',this)">Documentation</button>
    </div>

    <!-- ── FORM TAB ── -->
    <div class="tab-panel active" id="tab-form">

      <div class="card">
        <div class="card-head"><span class="card-title">🌐 Site Information</span></div>
        <div class="card-body">
          <div class="row-2">
            <div class="field"><label>Site Name <span>*</span></label><input class="input" id="f_site_name" placeholder="eliteali.com" oninput="syncToJson()"></div>
            <div class="field"><label>Site URL <span>*</span></label><input class="input" id="f_site_url" placeholder="https://yourdomain.com" oninput="syncToJson()"></div>
          </div>
          <div class="row-2">
            <div class="field"><label>Timezone</label>
              <select class="select" id="f_timezone" onchange="syncToJson()">
                <?php foreach (['UTC','America/New_York','America/Los_Angeles','America/Chicago','Europe/London','Europe/Berlin','Europe/Paris','Asia/Dubai','Asia/Singapore','Asia/Tokyo','Australia/Sydney'] as $tz): ?>
                <option value="<?= $tz ?>"><?= $tz ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field"><label>Currency</label>
              <select class="select" id="f_currency" onchange="syncToJson()">
                <option value="USD">USD ($)</option><option value="EUR">EUR (€)</option>
                <option value="GBP">GBP (£)</option><option value="BTC">BTC</option>
              </select>
            </div>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span class="card-title">🗄️ Database</span></div>
        <div class="card-body">
          <div class="row-3">
            <div class="field" style="grid-column:span 2"><label>Host <span>*</span></label><input class="input" id="f_db_host" placeholder="localhost" oninput="syncToJson()"></div>
            <div class="field"><label>Port</label><input class="input" id="f_db_port" type="number" placeholder="3306" oninput="syncToJson()"></div>
          </div>
          <div class="row-3">
            <div class="field"><label>Database Name <span>*</span></label><input class="input" id="f_db_name" placeholder="edgecash" oninput="syncToJson()"></div>
            <div class="field"><label>Username <span>*</span></label><input class="input" id="f_db_user" placeholder="root" oninput="syncToJson()"></div>
            <div class="field"><label>Password</label><input class="input" id="f_db_pass" type="password" placeholder="••••••••" oninput="syncToJson()"></div>
          </div>
          <button class="btn btn-secondary btn-sm" onclick="testDatabase()">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
            Test Connection
          </button>
          <span id="dbTestResult" style="margin-left:10px;font-size:12px"></span>
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span class="card-title">👤 Admin Account</span></div>
        <div class="card-body">
          <div class="row-2">
            <div class="field"><label>First Name</label><input class="input" id="f_admin_first" placeholder="Super" oninput="syncToJson()"></div>
            <div class="field"><label>Last Name</label><input class="input" id="f_admin_last" placeholder="Admin" oninput="syncToJson()"></div>
          </div>
          <div class="row-2">
            <div class="field"><label>Username <span>*</span></label><input class="input" id="f_admin_user" placeholder="admin" oninput="syncToJson()"></div>
            <div class="field"><label>Email <span>*</span></label><input class="input" id="f_admin_email" type="email" placeholder="admin@example.com" oninput="syncToJson()"></div>
          </div>
          <div class="field"><label>Password <span>*</span> <span style="font-weight:400;font-size:11px;color:var(--dim)">(min 8 chars)</span></label>
            <input class="input" id="f_admin_pass" type="text" placeholder="Admin@123456" oninput="syncToJson()">
            <div class="hint">Password will be securely hashed with bcrypt</div>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span class="card-title">⚙️ Platform Settings</span></div>
        <div class="card-body">
          <div class="row-2" style="margin-bottom:16px">
            <div class="toggle-wrap" onclick="toggleBool('f_require_approval')">
              <div class="toggle on" id="f_require_approval"></div>
              <span class="toggle-label">Require affiliate approval</span>
            </div>
            <div class="toggle-wrap" onclick="toggleBool('f_fraud_vpn')">
              <div class="toggle on" id="f_fraud_vpn"></div>
              <span class="toggle-label">VPN/Proxy detection</span>
            </div>
            <div class="toggle-wrap" onclick="toggleBool('f_fraud_bot')">
              <div class="toggle on" id="f_fraud_bot"></div>
              <span class="toggle-label">Bot detection</span>
            </div>
            <div class="toggle-wrap" onclick="toggleBool('f_fraud_dupe')">
              <div class="toggle on" id="f_fraud_dupe"></div>
              <span class="toggle-label">Duplicate click detection</span>
            </div>
            <div class="toggle-wrap" onclick="toggleBool('f_auto_approve')">
              <div class="toggle" id="f_auto_approve"></div>
              <span class="toggle-label">Auto-approve conversions</span>
            </div>
            <div class="toggle-wrap" onclick="toggleBool('f_auto_hide')">
              <div class="toggle" id="f_auto_hide"></div>
              <span class="toggle-label">Auto-hide conversions</span>
            </div>
          </div>
          <div class="row-2">
            <div class="field"><label>Min Payout ($)</label><input class="input" id="f_min_payout" type="number" placeholder="50" oninput="syncToJson()"></div>
            <div class="field"><label>Duplicate Window (hours)</label><input class="input" id="f_dupe_window" type="number" placeholder="24" oninput="syncToJson()"></div>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span class="card-title">📧 SMTP Email (optional)</span></div>
        <div class="card-body">
          <div class="row-2">
            <div class="field"><label>SMTP Host</label><input class="input" id="f_smtp_host" placeholder="smtp.gmail.com" oninput="syncToJson()"></div>
            <div class="field"><label>SMTP Port</label><input class="input" id="f_smtp_port" type="number" placeholder="587" oninput="syncToJson()"></div>
          </div>
          <div class="row-2">
            <div class="field"><label>Username</label><input class="input" id="f_smtp_user" placeholder="you@gmail.com" oninput="syncToJson()"></div>
            <div class="field"><label>Password</label><input class="input" id="f_smtp_pass" type="password" oninput="syncToJson()"></div>
          </div>
          <div class="row-2">
            <div class="field"><label>From Email</label><input class="input" id="f_smtp_from" type="email" placeholder="noreply@yourdomain.com" oninput="syncToJson()"></div>
            <div class="field"><label>From Name</label><input class="input" id="f_smtp_name" placeholder="eliteali.com" oninput="syncToJson()"></div>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span class="card-title">🎯 Demo Data</span></div>
        <div class="card-body">
          <div style="margin-bottom:12px">
            <div class="toggle-wrap" onclick="toggleBool('f_demo')">
              <div class="toggle" id="f_demo"></div>
              <span class="toggle-label">Seed demo data (sample affiliates, advertisers, offers)</span>
            </div>
          </div>
        </div>
      </div>

      <?php if ($installed): ?>
      <div class="card" style="border-color:rgba(239,68,68,.3)">
        <div class="card-head" style="background:rgba(239,68,68,.05)"><span class="card-title" style="color:var(--red)">⚠️ Danger Zone</span></div>
        <div class="card-body">
          <div class="toggle-wrap" onclick="toggleBool('f_force')">
            <div class="toggle" id="f_force"></div>
            <span class="toggle-label" style="color:var(--red)">Force reinstall — will DROP and recreate all tables</span>
          </div>
        </div>
      </div>
      <?php endif; ?>

    </div><!-- /tab-form -->

    <!-- ── JSON TAB ── -->
    <div class="tab-panel" id="tab-json">
      <div class="card">
        <div class="card-head">
          <span class="card-title">install.json Editor</span>
          <div style="display:flex;gap:8px">
            <button class="btn btn-secondary btn-sm" onclick="formatJson()">Format</button>
            <button class="btn btn-secondary btn-sm" onclick="validateJsonLive()">Validate</button>
            <button class="btn btn-secondary btn-sm" onclick="downloadJson()">⬇ Download</button>
          </div>
        </div>
        <div class="card-body" style="padding:16px">
          <div id="jsonStatus" style="margin-bottom:10px;display:none"></div>
          <textarea id="jsonEditor" class="json-area" spellcheck="false" oninput="onJsonEdit()" onkeydown="handleJsonTab(event)"><?= htmlspecialchars($jsonRaw) ?></textarea>
          <div style="display:flex;justify-content:space-between;margin-top:8px">
            <span id="jsonLineCount" style="font-size:11px;color:var(--dim)"></span>
            <span id="jsonValid" style="font-size:11px"></span>
          </div>
        </div>
      </div>
    </div><!-- /tab-json -->

    <!-- ── DOCS TAB ── -->
    <div class="tab-panel" id="tab-docs">
      <div class="card">
        <div class="card-head"><span class="card-title">Configuration Reference</span></div>
        <div class="card-body">
          <?php
          $docs = [
            'site.name' => ['string', true, 'Platform name shown in UI and emails'],
            'site.url' => ['string', true, 'Full URL of your site (no trailing slash)'],
            'site.timezone' => ['string', false, 'PHP timezone string (default: UTC)'],
            'site.currency' => ['string', false, 'Currency code: USD, EUR, GBP, BTC'],
            'database.host' => ['string', true, 'MySQL host (usually localhost)'],
            'database.port' => ['int', false, 'MySQL port (default: 3306)'],
            'database.name' => ['string', true, 'Database name to create/use'],
            'database.username' => ['string', true, 'MySQL username'],
            'database.password' => ['string', false, 'MySQL password (can be empty)'],
            'admin.username' => ['string', true, 'Admin login username'],
            'admin.email' => ['string', true, 'Admin email address'],
            'admin.password' => ['string', true, 'Admin password (min 8 chars)'],
            'settings.min_payout' => ['number', false, 'Minimum payout threshold in USD'],
            'settings.require_affiliate_approval' => ['bool', false, 'Require admin approval for new affiliates'],
            'settings.fraud_vpn' => ['bool', false, 'Enable VPN/proxy detection'],
            'settings.fraud_bot' => ['bool', false, 'Enable bot user-agent detection'],
            'settings.fraud_duplicate' => ['bool', false, 'Enable duplicate click detection'],
            'settings.fraud_duplicate_window' => ['string', false, 'Hours to consider a click duplicate'],
            'settings.proxycheck_key' => ['string', false, 'proxycheck.io API key for VPN detection'],
            'settings.iphub_key' => ['string', false, 'iphub.info API key for VPN detection'],
            'smtp.*' => ['object', false, 'SMTP email configuration (all optional)'],
            'demo_data.enabled' => ['bool', false, 'Seed sample data for testing'],
            'options.overwrite_existing' => ['bool', false, 'Skip if tables already exist'],
            'options.force' => ['bool', false, 'Drop and recreate all tables (DESTRUCTIVE)'],
          ];
          ?>
          <table style="width:100%;border-collapse:collapse;font-size:12px">
            <thead><tr style="background:rgba(0,0,0,.2)">
              <th style="padding:8px 12px;text-align:left;color:var(--dim);font-size:10px;text-transform:uppercase;letter-spacing:.5px">Key</th>
              <th style="padding:8px 12px;text-align:left;color:var(--dim);font-size:10px;text-transform:uppercase">Type</th>
              <th style="padding:8px 12px;text-align:left;color:var(--dim);font-size:10px;text-transform:uppercase">Req</th>
              <th style="padding:8px 12px;text-align:left;color:var(--dim);font-size:10px;text-transform:uppercase">Description</th>
            </tr></thead>
            <tbody>
              <?php foreach ($docs as $key => $meta): ?>
              <tr style="border-top:1px solid var(--border)">
                <td style="padding:8px 12px;font-family:monospace;color:var(--cyan)"><?= $key ?></td>
                <td style="padding:8px 12px;color:var(--purple-l)"><?= $meta[0] ?></td>
                <td style="padding:8px 12px"><?= $meta[1] ? '<span style="color:var(--red);font-size:10px">●</span>' : '' ?></td>
                <td style="padding:8px 12px;color:var(--muted)"><?= $meta[2] ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div><!-- /tab-docs -->

    <!-- ── ACTION BAR ── -->
    <div style="background:var(--bg2);border:1px solid var(--border);border-radius:var(--r);padding:20px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;position:sticky;bottom:20px;margin-top:8px">
      <div style="flex:1">
        <div class="prog-bar" id="progBar"><div class="prog-fill" id="progFill"></div></div>
        <div style="font-size:12px;color:var(--muted)" id="progLabel">Ready to install</div>
      </div>
      <button class="btn btn-secondary" onclick="runChecks()" id="btnCheck">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg>
        Check Requirements
      </button>
      <button class="btn btn-primary" onclick="startInstall()" id="btnInstall">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
        Install Now
      </button>
    </div>

    <!-- ── INSTALL LOG ── -->
    <div class="card" id="logCard" style="display:none;margin-top:16px">
      <div class="card-head"><span class="card-title">Install Log</span></div>
      <div class="card-body" style="padding:12px">
        <div class="log-box" id="logBox"></div>
      </div>
    </div>

  </div><!-- /max-width -->
</main>
</div><!-- /wrapper -->

<!-- ── RESULT OVERLAY ── -->
<div class="result-overlay" id="resultOverlay">
  <div class="result-card fade-up">
    <div class="result-icon" id="resultIcon"></div>
    <div class="result-title" id="resultTitle"></div>
    <div class="result-sub" id="resultSub"></div>
    <div class="result-details" id="resultDetails" style="display:none"></div>
    <div id="resultActions"></div>
  </div>
</div>

<script>
// ── State ──
const state = {
  json: {},
  step: 0,
  installing: false,
};

// ── Init ──
window.addEventListener('DOMContentLoaded', () => {
  loadJsonIntoForm();
  updateLineCount();
  setStep(0);
});

// ── Tab switching ──
function switchTab(name, btn) {
  document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
  document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
  btn.classList.add('active');
  document.getElementById('tab-' + name).classList.add('active');
  if (name === 'json') syncToJson();
}

// ── JSON ↔ Form sync ──
function getFormData() {
  return {
    site: {
      name: v('f_site_name') || 'eliteali.com',
      url: v('f_site_url') || '',
      timezone: v('f_timezone') || 'UTC',
      currency: v('f_currency') || 'USD',
    },
    database: {
      host: v('f_db_host') || 'localhost',
      port: parseInt(v('f_db_port')) || 3306,
      name: v('f_db_name') || 'edgecash',
      username: v('f_db_user') || 'root',
      password: v('f_db_pass') || '',
      charset: 'utf8mb4',
    },
    admin: {
      username: v('f_admin_user') || 'admin',
      email: v('f_admin_email') || '',
      password: v('f_admin_pass') || '',
      first_name: v('f_admin_first') || '',
      last_name: v('f_admin_last') || '',
    },
    settings: {
      min_payout: v('f_min_payout') || '50',
      require_affiliate_approval: isOn('f_require_approval'),
      auto_approve_conversions: isOn('f_auto_approve'),
      auto_hide_conversions: isOn('f_auto_hide'),
      fraud_vpn: isOn('f_fraud_vpn'),
      fraud_bot: isOn('f_fraud_bot'),
      fraud_duplicate: isOn('f_fraud_dupe'),
      fraud_duplicate_window: v('f_dupe_window') || '24',
      proxycheck_key: '',
      iphub_key: '',
    },
    smtp: {
      host: v('f_smtp_host') || '',
      port: parseInt(v('f_smtp_port')) || 587,
      username: v('f_smtp_user') || '',
      password: v('f_smtp_pass') || '',
      from_email: v('f_smtp_from') || '',
      from_name: v('f_smtp_name') || '',
      encryption: 'tls',
    },
    demo_data: { enabled: isOn('f_demo') },
    options: {
      overwrite_existing: false,
      force: isOn('f_force'),
    },
  };
}

function syncToJson() {
  const data = getFormData();
  const editor = document.getElementById('jsonEditor');
  editor.value = JSON.stringify(data, null, 2);
  onJsonEdit();
}

function loadJsonIntoForm() {
  try {
    const json = JSON.parse(document.getElementById('jsonEditor').value);
    state.json = json;
    const s = json.site || {};
    const db = json.database || {};
    const a = json.admin || {};
    const set = json.settings || {};
    const smtp = json.smtp || {};
    const demo = json.demo_data || {};
    const opts = json.options || {};

    setVal('f_site_name', s.name);
    setVal('f_site_url', s.url);
    setVal('f_timezone', s.timezone);
    setVal('f_currency', s.currency);
    setVal('f_db_host', db.host);
    setVal('f_db_port', db.port);
    setVal('f_db_name', db.name);
    setVal('f_db_user', db.username);
    setVal('f_db_pass', db.password);
    setVal('f_admin_user', a.username);
    setVal('f_admin_email', a.email);
    setVal('f_admin_pass', a.password);
    setVal('f_admin_first', a.first_name);
    setVal('f_admin_last', a.last_name);
    setVal('f_min_payout', set.min_payout);
    setVal('f_dupe_window', set.fraud_duplicate_window);
    setVal('f_smtp_host', smtp.host);
    setVal('f_smtp_port', smtp.port);
    setVal('f_smtp_user', smtp.username);
    setVal('f_smtp_pass', smtp.password);
    setVal('f_smtp_from', smtp.from_email);
    setVal('f_smtp_name', smtp.from_name);
    setToggle('f_require_approval', set.require_affiliate_approval !== false);
    setToggle('f_fraud_vpn', set.fraud_vpn !== false);
    setToggle('f_fraud_bot', set.fraud_bot !== false);
    setToggle('f_fraud_dupe', set.fraud_duplicate !== false);
    setToggle('f_auto_approve', !!set.auto_approve_conversions);
    setToggle('f_auto_hide', !!set.auto_hide_conversions);
    setToggle('f_demo', !!(demo.enabled));
    setToggle('f_force', !!(opts.force || opts.overwrite_existing));
  } catch (e) {}
}

function onJsonEdit() {
  updateLineCount();
  const editor = document.getElementById('jsonEditor');
  const validEl = document.getElementById('jsonValid');
  try {
    state.json = JSON.parse(editor.value);
    editor.classList.remove('err');
    editor.classList.add('ok');
    validEl.textContent = '✓ Valid JSON';
    validEl.style.color = 'var(--green)';
    loadJsonIntoForm();
  } catch (e) {
    editor.classList.remove('ok');
    editor.classList.add('err');
    validEl.textContent = '✗ ' + e.message;
    validEl.style.color = 'var(--red)';
  }
}

function formatJson() {
  try {
    const parsed = JSON.parse(document.getElementById('jsonEditor').value);
    document.getElementById('jsonEditor').value = JSON.stringify(parsed, null, 2);
    onJsonEdit();
  } catch (e) {
    alert('Invalid JSON: ' + e.message);
  }
}

function validateJsonLive() {
  syncToJson();
  const json = document.getElementById('jsonEditor').value;
  fetch('?action=validate_json', { method: 'POST', body: new URLSearchParams({ json }) })
    .then(r => r.json())
    .then(data => {
      const statusEl = document.getElementById('jsonStatus');
      statusEl.style.display = 'block';
      if (data.valid) {
        statusEl.innerHTML = '<div class="alert alert-success">✓ JSON is valid and all required fields are present.</div>';
      } else {
        statusEl.innerHTML = '<div class="alert alert-danger">✗ Validation errors:<br>• ' + data.errors.join('<br>• ') + '</div>';
      }
    });
}

function downloadJson() {
  syncToJson();
  fetch('?action=download_json', { method: 'POST', body: new URLSearchParams({ json: document.getElementById('jsonEditor').value }) })
    .then(r => r.blob())
    .then(blob => {
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = 'install.json';
      a.click();
    });
}

function updateLineCount() {
  const lines = (document.getElementById('jsonEditor').value.match(/\n/g) || []).length + 1;
  document.getElementById('jsonLineCount').textContent = lines + ' lines';
}

function handleJsonTab(e) {
  if (e.key === 'Tab') {
    e.preventDefault();
    const ta = e.target;
    const start = ta.selectionStart;
    const end = ta.selectionEnd;
    ta.value = ta.value.substring(0, start) + '  ' + ta.value.substring(end);
    ta.selectionStart = ta.selectionEnd = start + 2;
  }
}

// ── Toggle helpers ──
function toggleBool(id) {
  const el = document.getElementById(id);
  if (!el) return;
  el.classList.toggle('on');
  syncToJson();
}
function isOn(id) { return document.getElementById(id)?.classList.contains('on') ?? false; }
function setToggle(id, val) {
  const el = document.getElementById(id);
  if (!el) return;
  if (val) el.classList.add('on');
  else el.classList.remove('on');
}
function v(id) { return document.getElementById(id)?.value || ''; }
function setVal(id, val) { const el = document.getElementById(id); if (el && val !== undefined && val !== null) el.value = val; }

// ── System Checks ──
async function runChecks() {
  syncToJson();
  const json = document.getElementById('jsonEditor').value;
  setStep(2);
  setProgress(30, 'Running system checks...');
  document.getElementById('btnCheck').disabled = true;

  try {
    const res = await fetch('?action=check', { method: 'POST', body: new URLSearchParams({ json }) });
    const data = await res.json();

    // Update sidebar checks
    const checkList = document.getElementById('checkList');
    checkList.innerHTML = '';
    data.checks.forEach(c => {
      const cls = c.pass ? 'ok' : (c.required ? 'fail' : 'warn');
      const txt = c.pass ? 'OK' : (c.required ? 'FAIL' : 'WARN');
      checkList.innerHTML += `<div class="check-row"><span class="check-name">${c.label}</span><span class="check-badge ${cls}">${txt}</span></div>`;
      if (!c.pass && c.hint) checkList.innerHTML += `<div style="font-size:10px;color:var(--dim);padding:2px 10px 6px">→ ${c.hint}</div>`;
    });

    if (data.allPassed) {
      setProgress(60, 'All checks passed ✓');
      setStep(2, 'done');
      setStep(3, 'active');
    } else {
      setProgress(0, 'Some checks failed');
      setStep(2, 'error');
    }
  } catch (e) {
    setProgress(0, 'Check failed: ' + e.message);
  }
  document.getElementById('btnCheck').disabled = false;
}

// ── Install ──
async function startInstall() {
  if (state.installing) return;

  try { state.json = JSON.parse(document.getElementById('jsonEditor').value); }
  catch (e) { alert('Invalid JSON: ' + e.message); return; }

  if (!state.json.database?.name || !state.json.admin?.email || !state.json.admin?.password) {
    alert('Please fill in all required fields (database name, admin email, admin password).');
    return;
  }

  if (state.json.admin.password.length < 8) {
    alert('Admin password must be at least 8 characters.');
    return;
  }

  state.installing = true;
  document.getElementById('btnInstall').disabled = true;
  document.getElementById('btnInstall').innerHTML = '<span class="spin">⟳</span> Installing...';
  document.getElementById('logCard').style.display = 'block';
  document.getElementById('logBox').innerHTML = '';
  setStep(3, 'active');
  setProgress(10, 'Starting installation...');

  const json = document.getElementById('jsonEditor').value;
  const force = isOn('f_force') ? '1' : '0';

  try {
    const res = await fetch('?action=install', { method: 'POST', body: new URLSearchParams({ json, force }) });
    const data = await res.json();

    // Show log
    if (data.log) {
      data.log.forEach(line => addLog(line.type, line.msg));
    }

    if (data.success) {
      setProgress(100, 'Installation complete!');
      setStep(3, 'done');
      setStep(4, 'active');
      showSuccess(data);
    } else {
      setProgress(0, 'Installation failed');
      setStep(3, 'error');
      showError(data.error || 'Unknown error');
    }
  } catch (e) {
    setProgress(0, 'Network error');
    showError(e.message);
  }

  state.installing = false;
  document.getElementById('btnInstall').disabled = false;
  document.getElementById('btnInstall').innerHTML = '↯ Install Now';
}

function showSuccess(data) {
  const overlay = document.getElementById('resultOverlay');
  const cfg = state.json;
  document.getElementById('resultIcon').innerHTML = `<svg viewBox="0 0 72 72" fill="none" style="width:100%"><circle cx="36" cy="36" r="36" fill="rgba(16,185,129,0.15)"/><circle cx="36" cy="36" r="28" fill="rgba(16,185,129,0.25)"/><path d="M22 36l10 10 18-18" stroke="#10b981" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>`;
  document.getElementById('resultTitle').textContent = 'Installation Complete!';
  document.getElementById('resultSub').textContent = 'eliteali.com is ready. Log in to get started.';
  document.getElementById('resultDetails').style.display = 'block';
  document.getElementById('resultDetails').innerHTML = `
    <div class="result-detail-row"><span class="result-detail-label">Site URL</span><span class="result-detail-val">${cfg.site?.url || '/'}</span></div>
    <div class="result-detail-row"><span class="result-detail-label">Admin Email</span><span class="result-detail-val">${cfg.admin?.email || ''}</span></div>
    <div class="result-detail-row"><span class="result-detail-label">Admin Password</span><span class="result-detail-val">${cfg.admin?.password || ''}</span></div>
    <div class="result-detail-row"><span class="result-detail-label">Database</span><span class="result-detail-val">${cfg.database?.name || ''}</span></div>
  `;
  document.getElementById('resultActions').innerHTML = `
    <div style="display:flex;gap:8px;justify-content:center;margin-top:4px">
      <a href="${cfg.site?.url || '/'}" class="btn btn-primary">Go to Login →</a>
      <button class="btn btn-secondary" onclick="document.getElementById('resultOverlay').classList.remove('show')">Close</button>
    </div>
    <p style="font-size:11px;color:var(--red);margin-top:12px">⚠ Delete or restrict the /install/ directory now!</p>
  `;
  overlay.classList.add('show');
}

function showError(msg) {
  document.getElementById('resultIcon').innerHTML = `<svg viewBox="0 0 72 72" fill="none" style="width:100%"><circle cx="36" cy="36" r="36" fill="rgba(239,68,68,0.15)"/><circle cx="36" cy="36" r="28" fill="rgba(239,68,68,0.25)"/><path d="M26 26l20 20M46 26L26 46" stroke="#ef4444" stroke-width="3" stroke-linecap="round"/></svg>`;
  document.getElementById('resultTitle').textContent = 'Installation Failed';
  document.getElementById('resultTitle').style.color = 'var(--red)';
  document.getElementById('resultSub').textContent = msg;
  document.getElementById('resultDetails').style.display = 'none';
  document.getElementById('resultActions').innerHTML = `<button class="btn btn-secondary" onclick="document.getElementById('resultOverlay').classList.remove('show')">Close & Review Log</button>`;
  document.getElementById('resultOverlay').classList.add('show');
}

function addLog(type, msg) {
  const box = document.getElementById('logBox');
  const span = document.createElement('span');
  span.className = 'log-line ' + type;
  span.textContent = msg;
  box.appendChild(span);
  box.appendChild(document.createElement('br'));
  box.scrollTop = box.scrollHeight;
}

// ── Progress ──
function setProgress(pct, label) {
  document.getElementById('progFill').style.width = pct + '%';
  document.getElementById('progLabel').textContent = label;
}

// ── Step indicators ──
function setStep(idx, state = 'active') {
  const numEl = document.getElementById('sn' + idx);
  const lblEl = document.getElementById('sl' + idx);
  if (!numEl) return;
  numEl.className = 'step-num ' + state;
  lblEl.className = 'step-label ' + state;
  if (state === 'done') numEl.textContent = '✓';
  else numEl.textContent = idx + 1;
  if (idx > 0) {
    const conn = document.getElementById('sc' + (idx-1));
    if (conn && state === 'done') conn.classList.add('done');
  }
}

function jumpStep(idx) { setStep(idx, 'active'); }

// ── DB Test ──
async function testDatabase() {
  syncToJson();
  const result = document.getElementById('dbTestResult');
  result.textContent = '⟳ Testing...';
  result.style.color = 'var(--muted)';

  try {
    const json = document.getElementById('jsonEditor').value;
    const res = await fetch('?action=check', { method: 'POST', body: new URLSearchParams({ json }) });
    const data = await res.json();
    const dbCheck = data.checks?.find(c => c.label.includes('Database'));
    if (dbCheck?.pass) {
      result.textContent = '✓ Connected!';
      result.style.color = 'var(--green)';
    } else {
      result.textContent = '✗ Failed — check credentials';
      result.style.color = 'var(--red)';
    }
  } catch (e) {
    result.textContent = '✗ Error';
    result.style.color = 'var(--red)';
  }
}
</script>
</body>
</html>
<?php
}

// ══════════════════════════════════════════════════════════════════════════
// SHARED: Config loading & validation
// ══════════════════════════════════════════════════════════════════════════

function loadAndValidateJson(string $path, Logger $log): ?array {
    if (!file_exists($path)) {
        $log->error("Config file not found: $path");
        return null;
    }
    $raw = file_get_contents($path);
    $cfg = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $log->error("Invalid JSON: " . json_last_error_msg());
        return null;
    }
    $errors = validateConfig($cfg, $log);
    if (!empty($errors)) {
        foreach ($errors as $e) $log->error("  ✗ $e");
        return null;
    }
    return $cfg;
}

function validateConfig(array $cfg, Logger $log): array {
    $errors = [];
    $required = [
        'site.name' => $cfg['site']['name'] ?? '',
        'site.url' => $cfg['site']['url'] ?? '',
        'database.host' => $cfg['database']['host'] ?? '',
        'database.name' => $cfg['database']['name'] ?? '',
        'database.username' => $cfg['database']['username'] ?? '',
        'admin.username' => $cfg['admin']['username'] ?? '',
        'admin.email' => $cfg['admin']['email'] ?? '',
        'admin.password' => $cfg['admin']['password'] ?? '',
    ];
    foreach ($required as $key => $val) {
        if (empty($val)) $errors[] = "Required field missing: $key";
    }
    if (!empty($cfg['admin']['email']) && !filter_var($cfg['admin']['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = "admin.email is not a valid email address";
    }
    if (!empty($cfg['admin']['password']) && strlen($cfg['admin']['password']) < 8) {
        $errors[] = "admin.password must be at least 8 characters";
    }
    if (!empty($cfg['site']['url']) && !filter_var($cfg['site']['url'], FILTER_VALIDATE_URL)) {
        $errors[] = "site.url is not a valid URL";
    }
    return $errors;
}

// ══════════════════════════════════════════════════════════════════════════
// SHARED: System checks
// ══════════════════════════════════════════════════════════════════════════

function runSystemChecks(array $cfg): array {
    $checks = [];

    // PHP version
    $phpOk = version_compare(PHP_VERSION, '7.4.0', '>=');
    $checks[] = ['label' => 'PHP ≥ 7.4 (current: ' . PHP_VERSION . ')', 'pass' => $phpOk, 'required' => true, 'hint' => 'Upgrade PHP to 7.4 or higher'];

    // Extensions
    foreach (['pdo_mysql' => 'PDO MySQL extension', 'curl' => 'cURL extension', 'openssl' => 'OpenSSL extension', 'mbstring' => 'mbstring extension', 'json' => 'JSON extension'] as $ext => $label) {
        $checks[] = ['label' => $label, 'pass' => extension_loaded($ext), 'required' => true, 'hint' => "Install/enable the $ext PHP extension"];
    }

    // Writeable paths
    $checks[] = ['label' => 'Root directory writable', 'pass' => is_writable(ROOT), 'required' => true, 'hint' => 'Run: chmod 755 ' . ROOT];
    $checks[] = ['label' => 'Uploads directory writable', 'pass' => is_writable(ROOT . '/uploads'), 'required' => false, 'hint' => 'Run: chmod 755 ' . ROOT . '/uploads'];

    // Database connection
    if (!empty($cfg['database'])) {
        $db = $cfg['database'];
        try {
            $dsn = "mysql:host={$db['host']};port=" . ($db['port'] ?? 3306) . ";charset=" . ($db['charset'] ?? 'utf8mb4');
            $pdo = new PDO($dsn, $db['username'], $db['password'] ?? '', [PDO::ATTR_TIMEOUT => 5, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $checks[] = ['label' => 'Database connection (' . $db['host'] . ')', 'pass' => true, 'required' => true];
        } catch (PDOException $e) {
            $checks[] = ['label' => 'Database connection (' . $db['host'] . ')', 'pass' => false, 'required' => true, 'hint' => $e->getMessage()];
        }
    }

    return $checks;
}

// ══════════════════════════════════════════════════════════════════════════
// INSTALLER CLASS
// ══════════════════════════════════════════════════════════════════════════

class Installer {
    private array $cfg;
    private Logger $log;
    private ?PDO $pdo = null;

    public function __construct(array $cfg, Logger $log) {
        $this->cfg = $cfg;
        $this->log = $log;
    }

    public function run(): array {
        try {
            $this->log->section("Connecting to Database");
            $this->connectDb();

            $this->log->section("Creating Database");
            $this->createDatabase();

            $this->log->section("Running Migrations");
            $this->runSchema();

            $this->log->section("Creating Admin User");
            $this->createAdmin();

            $this->log->section("Applying Settings");
            $this->applySettings();

            if (!empty($this->cfg['demo_data']['enabled'])) {
                $this->log->section("Seeding Demo Data");
                $this->seedDemoData();
            }

            $this->log->section("Writing Configuration");
            $this->writeConfig();

            $this->log->section("Finalizing");
            $this->finalize();

            $this->log->success("✓ Installation complete!");
            return ['success' => true];
        } catch (Throwable $e) {
            $this->log->error("Fatal error: " . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    private function connectDb(): void {
        $db = $this->cfg['database'];
        $dsn = "mysql:host={$db['host']};port=" . ($db['port'] ?? 3306) . ";charset=" . ($db['charset'] ?? 'utf8mb4');
        $this->pdo = new PDO($dsn, $db['username'], $db['password'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $this->log->success("  ✓ Connected to MySQL at {$db['host']}:{$db['port']}");
    }

    private function createDatabase(): void {
        $name = $this->cfg['database']['name'];
        $this->pdo->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->pdo->exec("USE `$name`");
        $this->log->success("  ✓ Database `$name` ready");
    }

    private function runSchema(): void {
        $schemaPath = __DIR__ . '/schema.sql';
        if (!file_exists($schemaPath)) throw new RuntimeException("schema.sql not found at: $schemaPath");

        $sql = file_get_contents($schemaPath);

        // Handle force reinstall
        if (!empty($this->cfg['options']['force']) || !empty($this->cfg['options']['overwrite_existing'])) {
            $this->log->warn("  ⚠ Force mode: dropping existing tables...");
            $tables = $this->pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
            if ($tables) {
                $this->pdo->exec("SET FOREIGN_KEY_CHECKS=0");
                foreach ($tables as $table) {
                    $this->pdo->exec("DROP TABLE IF EXISTS `$table`");
                    $this->log->info("    Dropped: $table");
                }
                $this->pdo->exec("SET FOREIGN_KEY_CHECKS=1");
            }
        }

        $statements = array_filter(array_map('trim', explode(';', $sql)));
        $count = 0;
        foreach ($statements as $stmt) {
            if (!empty($stmt) && !str_starts_with($stmt, '--')) {
                $this->pdo->exec($stmt);
                if (preg_match('/CREATE TABLE.*?`(\w+)`/i', $stmt, $m)) {
                    $this->log->success("  ✓ Table: {$m[1]}");
                    $count++;
                }
            }
        }
        $this->log->success("  ✓ $count tables created/verified");
    }

    private function createAdmin(): void {
        $a = $this->cfg['admin'];

        // Check if admin already exists
        $existing = $this->pdo->prepare("SELECT id FROM users WHERE email=? OR username=?");
        $existing->execute([$a['email'], $a['username']]);
        if ($existing->fetch()) {
            if (empty($this->cfg['options']['force'])) {
                $this->log->warn("  ⚠ Admin user already exists, skipping");
                return;
            }
            $this->pdo->prepare("DELETE FROM users WHERE role='admin'")->execute();
        }

        $hashed = password_hash($a['password'], PASSWORD_BCRYPT, ['cost' => 12]);
        $apiKey = 'ac2_' . bin2hex(random_bytes(28));
        $stmt = $this->pdo->prepare("INSERT INTO users (username, email, password, role, status, api_key, first_name, last_name, created_at) VALUES (?,?,?,?,?,?,?,?,NOW())");
        $stmt->execute([$a['username'], $a['email'], $hashed, 'admin', 'active', $apiKey, $a['first_name'] ?? '', $a['last_name'] ?? '']);

        $this->log->success("  ✓ Admin user '{$a['username']}' created");
        $this->log->info("    Email   : {$a['email']}");
        $this->log->info("    API Key : {$apiKey}");
    }

    private function applySettings(): void {
        $s = $this->cfg['settings'] ?? [];
        $site = $this->cfg['site'] ?? [];
        $smtp = $this->cfg['smtp'] ?? [];

        $defaults = [
            'site_name'                   => $site['name'] ?? 'eliteali.com',
            'site_url'                    => rtrim($site['url'] ?? '', '/'),
            'currency'                    => $site['currency'] ?? 'USD',
            'timezone'                    => $site['timezone'] ?? 'UTC',
            'min_payout'                  => $s['min_payout'] ?? '50',
            'require_affiliate_approval'  => $this->bool($s['require_affiliate_approval'] ?? true),
            'auto_approve_conversions'    => $this->bool($s['auto_approve_conversions'] ?? false),
            'auto_hide_conversions'       => $this->bool($s['auto_hide_conversions'] ?? false),
            'fraud_vpn'                   => $this->bool($s['fraud_vpn'] ?? true),
            'fraud_bot'                   => $this->bool($s['fraud_bot'] ?? true),
            'fraud_duplicate'             => $this->bool($s['fraud_duplicate'] ?? true),
            'fraud_duplicate_window'      => $s['fraud_duplicate_window'] ?? '24',
            'proxycheck_key'              => $s['proxycheck_key'] ?? '',
            'iphub_key'                   => $s['iphub_key'] ?? '',
            'smtp_host'                   => $smtp['host'] ?? '',
            'smtp_port'                   => (string)($smtp['port'] ?? 587),
            'smtp_user'                   => $smtp['username'] ?? '',
            'smtp_pass'                   => $smtp['password'] ?? '',
            'smtp_from'                   => $smtp['from_email'] ?? '',
            'smtp_name'                   => $smtp['from_name'] ?? ($site['name'] ?? 'eliteali.com'),
            'smtp_encryption'             => $smtp['encryption'] ?? 'tls',
            'installed'                   => '1',
            'install_date'                => date('Y-m-d H:i:s'),
            'installer_version'           => INSTALLER_VERSION,
        ];

        $stmt = $this->pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        foreach ($defaults as $key => $val) {
            $stmt->execute([$key, $val]);
        }
        $this->log->success("  ✓ " . count($defaults) . " settings applied");
    }

    private function seedDemoData(): void {
        $demo = $this->cfg['demo_data'];
        $numAff = (int)($demo['affiliates'] ?? 3);
        $numAdv = (int)($demo['advertisers'] ?? 2);
        $numOffers = (int)($demo['offers'] ?? 5);

        // Seed advertisers
        for ($i = 1; $i <= $numAdv; $i++) {
            try {
                $this->pdo->prepare("INSERT INTO users (username, email, password, role, status, api_key, company, created_at) VALUES (?,?,?,?,?,?,?,NOW())")
                    ->execute(["advertiser{$i}", "advertiser{$i}@demo.com", password_hash("Demo@1234", PASSWORD_BCRYPT), 'advertiser', 'active', 'ac2_' . bin2hex(random_bytes(28)), "Demo Company {$i}"]);
            } catch (PDOException $e) {}
        }

        // Seed affiliates
        for ($i = 1; $i <= $numAff; $i++) {
            try {
                $this->pdo->prepare("INSERT INTO users (username, email, password, role, status, api_key, created_at) VALUES (?,?,?,?,?,?,NOW())")
                    ->execute(["affiliate{$i}", "affiliate{$i}@demo.com", password_hash("Demo@1234", PASSWORD_BCRYPT), 'affiliate', 'active', 'ac2_' . bin2hex(random_bytes(28))]);
            } catch (PDOException $e) {}
        }

        // Seed offers
        $advId = (int)($this->pdo->query("SELECT id FROM users WHERE role='advertiser' LIMIT 1")->fetchColumn() ?: 0);
        $sampleOffers = [
            ['Crypto Trading Pro', 'CPA', 35.00, 'Finance', 'US,GB,CA,AU'],
            ['VPN Premium Plus', 'CPA', 8.50, 'Software', 'US,DE,FR,NL'],
            ['Online Casino Gold', 'RevShare', 50.00, 'Gambling', 'GB,SE,FI,NO'],
            ['Health Supplement', 'CPA', 25.00, 'Health', 'US,CA,AU'],
            ['Game Credits', 'CPL', 3.00, 'Gaming', ''],
            ['Insurance Quote', 'CPL', 12.00, 'Finance', 'US'],
            ['Dating App Pro', 'CPL', 4.50, 'Dating', 'US,GB,AU,CA'],
        ];

        for ($i = 0; $i < min($numOffers, count($sampleOffers)); $i++) {
            [$name, $type, $payout, $cat, $geo] = $sampleOffers[$i];
            try {
                $this->pdo->prepare("INSERT INTO offers (advertiser_id, name, payout, payout_type, category, geo_targets, tracking_url, status, created_at) VALUES (?,?,?,?,?,?,?,?,NOW())")
                    ->execute([$advId, $name, $payout, $type, $cat, $geo, "https://demo.example.com/lander?cid={click_id}&s1={sub1}", 'active']);
            } catch (PDOException $e) {}
        }

        $this->log->success("  ✓ Demo data: {$numAdv} advertisers, {$numAff} affiliates, {$numOffers} offers");
        $this->log->info("    Demo password for all accounts: Demo@1234");
    }

    private function writeConfig(): void {
        $db   = $this->cfg['database'];
        $site = $this->cfg['site'];
        $appKey = bin2hex(random_bytes(32));

        // PHP
        $content  = "<?php\n";
        $content .= "// eliteali.com Configuration — Generated " . date('Y-m-d H:i:s') . "\n";
        $content .= "// Do NOT commit this file to version control.\n\n";
        $content .= "define('DB_HOST',   " . var_export($db['host'], true) . ");\n";
        $content .= "define('DB_PORT',   " . var_export((int)($db['port'] ?? 3306), true) . ");\n";
        $content .= "define('DB_NAME',   " . var_export($db['name'], true) . ");\n";
        $content .= "define('DB_USER',   " . var_export($db['username'], true) . ");\n";
        $content .= "define('DB_PASS',   " . var_export($db['password'] ?? '', true) . ");\n";
        $content .= "define('SITE_URL',  " . var_export(rtrim($site['url'] ?? '', '/'), true) . ");\n";
        $content .= "define('SITE_NAME', " . var_export($site['name'] ?? 'eliteali.com', true) . ");\n";
        $content .= "define('APP_KEY',   " . var_export($appKey, true) . ");\n";
        $content .= "define('INSTALLED', true);\n";

        if (!file_put_contents(ROOT . '/config.php', $content)) {
            throw new RuntimeException("Cannot write config.php — check directory permissions");
        }
        $this->log->success("  ✓ config.php written");

        // Optionally backup existing config
        if (!empty($this->cfg['options']['backup_existing_config'])) {
            $backup = ROOT . '/config.bak.' . date('YmdHis') . '.php';
            if (file_exists(ROOT . '/config.php.bak')) copy(ROOT . '/config.php.bak', $backup);
        }
    }

    private function finalize(): void {
        file_put_contents(ROOT . '/install/installed.lock', json_encode([
            'installed_at'    => date('c'),
            'installer'       => 'auto-installer/' . INSTALLER_VERSION,
            'site_name'       => $this->cfg['site']['name'] ?? '',
            'db_name'         => $this->cfg['database']['name'] ?? '',
            'admin_email'     => $this->cfg['admin']['email'] ?? '',
        ], JSON_PRETTY_PRINT));

        // Set secure permissions on config
        if (!empty($this->cfg['options']['set_file_permissions'])) {
            @chmod(ROOT . '/config.php', 0640);
            $this->log->info("  Permissions set on config.php (0640)");
        }

        $this->log->success("  ✓ Lock file written");
    }

    private function bool($val): string {
        return ($val === true || $val === 1 || $val === '1' || $val === 'true') ? '1' : '0';
    }
}

// ══════════════════════════════════════════════════════════════════════════
// LOGGER CLASS
// ══════════════════════════════════════════════════════════════════════════

class Logger {
    private bool $cli;
    private array $buffer = [];

    public function __construct(bool $cli) { $this->cli = $cli; }

    public function header(string $msg): void  { $this->write('head', "═══ $msg ═══"); }
    public function section(string $msg): void { $this->write('head', "\n── $msg"); }
    public function success(string $msg): void { $this->write('success', $msg); }
    public function info(string $msg): void    { $this->write('info', $msg); }
    public function warn(string $msg): void    { $this->write('warn', $msg); }
    public function error(string $msg): void   { $this->write('error', $msg); }

    private function write(string $type, string $msg): void {
        $this->buffer[] = ['type' => $type, 'msg' => $msg];
        if ($this->cli) {
            $colors = ['head' => "\033[1;35m", 'success' => "\033[32m", 'info' => "\033[90m", 'warn' => "\033[33m", 'error' => "\033[31m"];
            $reset  = "\033[0m";
            echo ($colors[$type] ?? '') . $msg . $reset . "\n";
        }
    }

    public function getBuffer(): array { return $this->buffer; }
}
