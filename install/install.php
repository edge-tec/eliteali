<?php
session_start();
$step = (int)($_GET['step'] ?? 1);
$receipt = $_SESSION['install_receipt'] ?? null;
unset($_SESSION['install_receipt']);
$installed = false;

// Prevent re-running the web installer on an already installed production site
if (file_exists(__DIR__ . '/../config.php')) {
    require_once __DIR__ . '/../config.php';
    $installed = defined('INSTALLED') && INSTALLED === true;
    if ($installed && !($step === 3 && $_SERVER['REQUEST_METHOD'] === 'GET' && is_array($receipt))) {
        http_response_code(403);
        exit('mailszo.com is already installed. Remove config.php to reinstall.');
    }
}
define('INSTALL_MODE', true);

$hasDetails = isset(
    $_SESSION['install']['admin_user'],
    $_SESSION['install']['admin_email'],
    $_SESSION['install']['admin_password']
);
if (!$installed && $step !== 1 && !($step === 2 && $hasDetails)) {
    header('Location: install.php?step=1');
    exit;
}
$error = '';
$success = '';

if ($step === 1 && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['install'] = $_POST;
    header('Location: install.php?step=2');
    exit;
}

if ($step === 2 && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $host = $_POST['db_host'];
    $name = $_POST['db_name'];
    $user = $_POST['db_user'];
    $pass = $_POST['db_pass'];
    $port = $_POST['db_port'] ?? 3306;

    try {
        $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
        ]);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `$name`");

        $sql = file_get_contents(__DIR__ . '/schema.sql');
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $query) {
            if (!empty($query)) $pdo->exec($query);
        }

        $adminPass = password_hash($_SESSION['install']['admin_password'], PASSWORD_BCRYPT);
        $apiKey = bin2hex(random_bytes(32));
        $stmt = $pdo->prepare("INSERT INTO users (username, email, password, role, status, api_key, created_at) VALUES (?, ?, ?, 'admin', 'active', ?, NOW())");
        $stmt->execute([$_SESSION['install']['admin_user'], $_SESSION['install']['admin_email'], $adminPass, $apiKey]);

        $defaults = [
            'site_name' => $_SESSION['install']['site_name'] ?? 'mailszo.com',
            'site_url' => $_SESSION['install']['site_url'] ?? '',
            'currency' => 'USD',
            'timezone' => 'UTC',
            'min_payout' => '50',
            'fraud_vpn' => '1',
            'fraud_bot' => '1',
            'fraud_duplicate' => '1',
            'fraud_duplicate_window' => '24',
            'auto_approve_conversions' => '0',
            'require_affiliate_approval' => '1',
            'smtp_host' => '',
            'smtp_port' => '587',
            'smtp_user' => '',
            'smtp_pass' => '',
            'smtp_from' => '',
            'smtp_name' => '',
            'installed' => '1',
            'install_date' => date('Y-m-d H:i:s'),
        ];
        $s = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        foreach ($defaults as $k => $v) $s->execute([$k, $v]);

        $cfg = "<?php\ndefine('DB_HOST', " . var_export($host, true) . ");\ndefine('DB_PORT', " . var_export((int)$port, true) . ");\ndefine('DB_NAME', " . var_export($name, true) . ");\ndefine('DB_USER', " . var_export($user, true) . ");\ndefine('DB_PASS', " . var_export($pass, true) . ");\ndefine('SITE_URL', " . var_export(rtrim($_SESSION['install']['site_url'] ?? '', '/'), true) . ");\ndefine('SITE_NAME', " . var_export($_SESSION['install']['site_name'] ?? 'mailszo.com', true) . ");\ndefine('APP_KEY', " . var_export(bin2hex(random_bytes(32)), true) . ");\ndefine('INSTALLED', true);\n";
        if (file_put_contents(dirname(__DIR__) . '/config.php', $cfg, LOCK_EX) !== strlen($cfg)) {
            throw new RuntimeException('Could not save config.php. Check directory permissions.');
        }
        file_put_contents(__DIR__ . '/installed.lock', date('Y-m-d H:i:s'));

        $_SESSION['install_receipt'] = [
            'site_url' => $_SESSION['install']['site_url'] ?? '/',
            'admin_email' => $_SESSION['install']['admin_email'],
        ];
        unset($_SESSION['install']);
        header('Location: install.php?step=3', true, 303);
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

function reqCheck($ext) {
    return extension_loaded($ext);
}
$checks = [
    'PHP >= 7.4' => version_compare(PHP_VERSION, '7.4.0', '>='),
    'PDO MySQL' => reqCheck('pdo_mysql'),
    'cURL' => reqCheck('curl'),
    'OpenSSL' => reqCheck('openssl'),
    'mbstring' => reqCheck('mbstring'),
    'config writable' => is_writable(dirname(__DIR__)),
    'uploads writable' => is_writable(dirname(__DIR__) . '/uploads'),
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>mailszo.com – Installer</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<style>
  *{margin:0;padding:0;box-sizing:border-box}
  body{font-family:'Inter',sans-serif;background:#0d1117;color:#e2e8f0;min-height:100vh;display:flex;align-items:center;justify-content:center}
  .installer{width:100%;max-width:620px;padding:24px}
  .logo{text-align:center;margin-bottom:32px}
  .logo h1{font-size:32px;font-weight:800;background:linear-gradient(135deg,#7c3aed,#06b6d4);-webkit-background-clip:text;-webkit-text-fill-color:transparent;letter-spacing:-1px}
  .logo p{color:#64748b;font-size:14px;margin-top:4px}
  .steps{display:flex;justify-content:center;gap:0;margin-bottom:32px}
  .step-item{display:flex;align-items:center;gap:8px}
  .step-dot{width:32px;height:32px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:600;border:2px solid #2d3748;color:#64748b;transition:.3s}
  .step-dot.active{background:linear-gradient(135deg,#7c3aed,#06b6d4);border-color:transparent;color:#fff}
  .step-dot.done{background:#10b981;border-color:transparent;color:#fff}
  .step-line{width:48px;height:2px;background:#2d3748;margin:0 4px}
  .step-line.done{background:#10b981}
  .card{background:#161b27;border:1px solid #1e2a3a;border-radius:16px;padding:32px;box-shadow:0 20px 60px rgba(0,0,0,.5)}
  .card h2{font-size:20px;font-weight:700;margin-bottom:4px;color:#f1f5f9}
  .card p.sub{color:#64748b;font-size:14px;margin-bottom:24px}
  .form-group{margin-bottom:18px}
  .form-group label{display:block;font-size:13px;font-weight:500;color:#94a3b8;margin-bottom:6px}
  .form-group input{width:100%;background:#0d1117;border:1px solid #2d3748;border-radius:8px;padding:11px 14px;color:#e2e8f0;font-size:14px;outline:none;transition:.2s;font-family:inherit}
  .form-group input:focus{border-color:#7c3aed;box-shadow:0 0 0 3px rgba(124,58,237,.15)}
  .form-row{display:grid;grid-template-columns:1fr 1fr;gap:16px}
  .btn{width:100%;padding:13px;border:none;border-radius:10px;font-size:15px;font-weight:600;cursor:pointer;transition:.2s;font-family:inherit;margin-top:8px}
  .btn-primary{background:linear-gradient(135deg,#7c3aed,#06b6d4);color:#fff}
  .btn-primary:hover{opacity:.9;transform:translateY(-1px)}
  .check-item{display:flex;align-items:center;justify-content:space-between;padding:10px 14px;border-radius:8px;margin-bottom:8px;background:#0d1117}
  .check-item .label{font-size:14px;color:#94a3b8}
  .badge{padding:3px 10px;border-radius:20px;font-size:12px;font-weight:600}
  .badge-ok{background:rgba(16,185,129,.15);color:#10b981}
  .badge-fail{background:rgba(239,68,68,.15);color:#ef4444}
  .alert{padding:12px 16px;border-radius:8px;font-size:14px;margin-bottom:20px}
  .alert-danger{background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.3);color:#ef4444}
  .alert-success{background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.3);color:#10b981}
  .success-icon{text-align:center;margin-bottom:24px}
  .success-icon svg{width:72px;height:72px}
  .success-detail{background:#0d1117;border-radius:10px;padding:16px;margin-bottom:20px}
  .success-detail p{font-size:13px;color:#64748b;margin-bottom:6px}
  .success-detail strong{color:#e2e8f0}
  .divider{border:none;border-top:1px solid #1e2a3a;margin:20px 0}
</style>
</head>
<body>
<div class="installer">
  <div class="logo">
    <h1>mailszo.com</h1>
    <p>CPA Affiliate Tracking Platform</p>
  </div>
  <div class="steps">
    <div class="step-item">
      <div class="step-dot <?= $step > 1 ? 'done' : ($step == 1 ? 'active' : '') ?>">
        <?= $step > 1 ? '✓' : '1' ?>
      </div>
    </div>
    <div class="step-line <?= $step > 1 ? 'done' : '' ?>"></div>
    <div class="step-item">
      <div class="step-dot <?= $step > 2 ? 'done' : ($step == 2 ? 'active' : '') ?>">
        <?= $step > 2 ? '✓' : '2' ?>
      </div>
    </div>
    <div class="step-line <?= $step > 2 ? 'done' : '' ?>"></div>
    <div class="step-item">
      <div class="step-dot <?= $step == 3 ? 'active' : '' ?>">3</div>
    </div>
  </div>

  <?php if ($step === 1): ?>
  <div class="card">
    <h2>System Requirements</h2>
    <p class="sub">Verify your server meets all requirements before continuing.</p>
    <?php foreach($checks as $label => $ok): ?>
    <div class="check-item">
      <span class="label"><?= htmlspecialchars($label) ?></span>
      <span class="badge <?= $ok ? 'badge-ok' : 'badge-fail' ?>"><?= $ok ? '✓ OK' : '✗ Failed' ?></span>
    </div>
    <?php endforeach; ?>
    <?php if (in_array(false, $checks)): ?>
    <div class="alert alert-danger" style="margin-top:16px">Please fix the failed requirements before continuing.</div>
    <?php else: ?>
    <hr class="divider">
    <form method="POST">
      <div class="form-group">
        <label>Site Name</label>
        <input type="text" name="site_name" value="mailszo.com" required>
      </div>
      <div class="form-group">
        <label>Site URL</label>
        <input type="url" name="site_url" value="http://<?= $_SERVER['HTTP_HOST'] ?>" required>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Admin Username</label>
          <input type="text" name="admin_user" value="admin" required>
        </div>
        <div class="form-group">
          <label>Admin Email</label>
          <input type="email" name="admin_email" required>
        </div>
      </div>
      <div class="form-group">
        <label>Admin Password</label>
        <input type="password" name="admin_password" required minlength="8">
      </div>
      <button type="submit" class="btn btn-primary">Continue to Database Setup →</button>
    </form>
    <?php endif; ?>
  </div>

  <?php elseif ($step === 2): ?>
  <div class="card">
    <h2>Database Configuration</h2>
    <p class="sub">Enter your MySQL database credentials.</p>
    <?php if ($error): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <form method="POST">
      <div class="form-row">
        <div class="form-group">
          <label>Database Host</label>
          <input type="text" name="db_host" value="localhost" required>
        </div>
        <div class="form-group">
          <label>Port</label>
          <input type="number" name="db_port" value="3306">
        </div>
      </div>
      <div class="form-group">
        <label>Database Name</label>
        <input type="text" name="db_name" value="edgecash" required>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Username</label>
          <input type="text" name="db_user" value="root" required>
        </div>
        <div class="form-group">
          <label>Password</label>
          <input type="password" name="db_pass">
        </div>
      </div>
      <button type="submit" class="btn btn-primary">Install Database & Create Tables →</button>
    </form>
  </div>

  <?php elseif ($step === 3): ?>
  <div class="card">
    <div class="success-icon">
      <svg viewBox="0 0 72 72" fill="none">
        <circle cx="36" cy="36" r="36" fill="rgba(16,185,129,0.15)"/>
        <circle cx="36" cy="36" r="28" fill="rgba(16,185,129,0.25)"/>
        <path d="M22 36l10 10 18-18" stroke="#10b981" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
      </svg>
    </div>
    <h2 style="text-align:center">Installation Complete!</h2>
    <p class="sub" style="text-align:center">mailszo.com has been installed successfully.</p>
    <div class="success-detail">
      <p>Login URL</p>
      <strong><?= htmlspecialchars($receipt['site_url'] ?? '/') ?></strong>
      <hr class="divider" style="margin:12px 0">
      <p>Admin Email</p>
      <strong><?= htmlspecialchars($receipt['admin_email'] ?? '') ?></strong>
    </div>
    <div class="alert alert-danger">
      <strong>Security:</strong> Delete or restrict access to the <code>/install</code> directory immediately!
    </div>
    <a href="../" class="btn btn-primary" style="display:block;text-align:center;text-decoration:none;line-height:46px">Go to Login Panel →</a>
  </div>
  <?php endif; ?>
</div>
</body>
</html>
