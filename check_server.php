<?php
/**
 * eliteali.com — Server Diagnostics Script
 * Upload this file to your web root, open it in browser, then DELETE it after fixing.
 */
if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
    if (defined('INSTALLED') && INSTALLED === true) {
        require_once __DIR__ . '/core/functions.php';
        startSecureSession();
        sendSecurityHeaders();
        $user = requireRole('admin');
        if (file_exists(__DIR__ . '/core/services/AdminRbacService.php')) {
            require_once __DIR__ . '/core/services/AdminRbacService.php';
            if (!(new AdminRbacService())->hasPermission($user, 'system')) {
                http_response_code(403);
                exit('403 Forbidden — System administrator permission required.');
            }
        }
    }
}
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html>
<head>
<title>Server Diagnostics</title>
<style>
body{font-family:monospace;max-width:800px;margin:40px auto;padding:0 20px;background:#0f0f0f;color:#e0e0e0}
h1{color:#fff;border-bottom:1px solid #333;padding-bottom:10px}
h2{color:#aaa;margin-top:30px;font-size:14px;text-transform:uppercase;letter-spacing:1px}
.ok{color:#22c55e;font-weight:bold}
.fail{color:#ef4444;font-weight:bold}
.warn{color:#f59e0b;font-weight:bold}
table{width:100%;border-collapse:collapse;margin:10px 0}
td,th{padding:8px 12px;text-align:left;border-bottom:1px solid #222;font-size:13px}
th{color:#666;font-weight:normal;width:200px}
.box{background:#1a1a1a;border:1px solid #333;border-radius:6px;padding:16px;margin:10px 0;font-size:12px;line-height:1.8}
.cmd{background:#111;border:1px solid #2a2a2a;border-radius:4px;padding:12px 16px;font-size:12px;color:#60a5fa;margin:8px 0}
</style>
</head>
<body>
<h1>🔧 eliteali.com Server Diagnostics</h1>
<p style="color:#888;font-size:12px">Run this, fix any ❌ items, then <strong>delete this file immediately</strong>.</p>

<h2>PHP Environment</h2>
<table>
<?php
$checks = [
    'PHP Version'       => [PHP_VERSION, version_compare(PHP_VERSION, '7.4', '>=')],
    'PDO'               => [extension_loaded('pdo') ? 'loaded' : 'MISSING', extension_loaded('pdo')],
    'PDO MySQL'         => [extension_loaded('pdo_mysql') ? 'loaded' : 'MISSING', extension_loaded('pdo_mysql')],
    'mbstring'          => [extension_loaded('mbstring') ? 'loaded' : 'MISSING', extension_loaded('mbstring')],
    'curl'              => [extension_loaded('curl') ? 'loaded' : 'MISSING', extension_loaded('curl')],
    'json'              => [extension_loaded('json') ? 'loaded' : 'MISSING', extension_loaded('json')],
    'openssl'           => [extension_loaded('openssl') ? 'loaded' : 'MISSING', extension_loaded('openssl')],
    'Session support'   => [session_status() !== PHP_SESSION_DISABLED ? 'ok' : 'DISABLED', session_status() !== PHP_SESSION_DISABLED],
    'Document root'     => [$_SERVER['DOCUMENT_ROOT'], true],
    'Script path'       => [__FILE__, true],
    'REQUEST_URI'       => [$_SERVER['REQUEST_URI'], true],
];
foreach ($checks as $label => [$val, $ok]):
?>
<tr>
  <th><?= htmlspecialchars($label) ?></th>
  <td><?= $ok ? '<span class="ok">✓</span>' : '<span class="fail">✗</span>' ?> <?= htmlspecialchars($val) ?></td>
</tr>
<?php endforeach; ?>
</table>

<h2>mod_rewrite / .htaccess</h2>
<?php
$htFile  = __DIR__ . '/.htaccess';
$hasHt   = file_exists($htFile);
$modRew  = function_exists('apache_get_modules') ? in_array('mod_rewrite', apache_get_modules()) : null;
?>
<table>
<tr>
  <th>.htaccess exists</th>
  <td><?= $hasHt ? '<span class="ok">✓ YES</span>' : '<span class="fail">✗ NOT FOUND — upload it!</span>' ?></td>
</tr>
<tr>
  <th>mod_rewrite loaded</th>
  <td>
    <?php if ($modRew === true): ?><span class="ok">✓ YES</span>
    <?php elseif ($modRew === false): ?><span class="fail">✗ NOT LOADED — run: a2enmod rewrite</span>
    <?php else: ?><span class="warn">⚠ Cannot detect (nginx or PHP-FPM). Check manually.</span>
    <?php endif; ?>
  </td>
</tr>
<tr>
  <th>REDIRECT_STATUS set</th>
  <td>
    <?= isset($_SERVER['REDIRECT_STATUS'])
      ? '<span class="ok">✓ YES — mod_rewrite is active</span>'
      : '<span class="warn">⚠ Not set — .htaccess rewrites may NOT be working</span>' ?>
  </td>
</tr>
</table>

<?php if (!isset($_SERVER['REDIRECT_STATUS']) && !isset($_SERVER['SCRIPT_URL'])): ?>
<div class="box" style="border-color:#ef4444">
  <strong style="color:#ef4444">🚨 PROBLEM DETECTED: mod_rewrite is not routing requests through .htaccess.</strong><br><br>
  This causes 404 errors for all panel URLs (/admin, /affiliate, etc.).<br><br>
  <strong>Fix options:</strong><br>
  1️⃣  <strong>Apache vhost</strong> — add <code>AllowOverride All</code> to your &lt;VirtualHost&gt; block (see below)<br>
  2️⃣  <strong>Apache global</strong> — edit <code>/etc/apache2/apache2.conf</code> and set <code>AllowOverride All</code><br>
  3️⃣  <strong>cPanel / WHM</strong> — enable "Rewrite Rules" in MultiPHP INI or vhost editor<br>
  4️⃣  <strong>Nginx</strong> — use the nginx.conf block provided below instead of .htaccess<br>
</div>
<?php endif; ?>

<h2>File System</h2>
<?php
$paths = [
    'config.php'               => __DIR__ . '/config.php',
    'install/installed.lock'   => __DIR__ . '/install/installed.lock',
    'core/functions.php'       => __DIR__ . '/core/functions.php',
    'core/tracker.php'         => __DIR__ . '/core/tracker.php',
    'admin/index.php'          => __DIR__ . '/admin/index.php',
    'admin/pages/clicks.php'   => __DIR__ . '/admin/pages/clicks.php',
    'assets/css/style.css'     => __DIR__ . '/assets/css/style.css',
    '.htaccess'                => __DIR__ . '/.htaccess',
];
?>
<table>
<?php foreach ($paths as $label => $path): ?>
<tr>
  <th><?= $label ?></th>
  <td><?= file_exists($path) ? '<span class="ok">✓ exists</span>' : '<span class="fail">✗ MISSING</span>' ?></td>
</tr>
<?php endforeach; ?>
</table>

<h2>Fix: Apache VirtualHost Config</h2>
<p style="color:#888;font-size:12px">Add or update your vhost at <code>/etc/apache2/sites-available/edgecash.conf</code>:</p>
<div class="cmd">&lt;VirtualHost *:80&gt;
    ServerName eliteali.com
    ServerAlias www.eliteali.com
    DocumentRoot /path/to/edgecash

    &lt;Directory /path/to/edgecash&gt;
        Options -Indexes +FollowSymLinks
        <strong>AllowOverride All</strong>
        Require all granted
    &lt;/Directory&gt;

    ErrorLog  ${APACHE_LOG_DIR}/edgecash_error.log
    CustomLog ${APACHE_LOG_DIR}/edgecash_access.log combined
&lt;/VirtualHost&gt;

&lt;VirtualHost *:443&gt;
    ServerName eliteali.com
    ServerAlias www.eliteali.com
    DocumentRoot /path/to/edgecash

    &lt;Directory /path/to/edgecash&gt;
        Options -Indexes +FollowSymLinks
        <strong>AllowOverride All</strong>
        Require all granted
    &lt;/Directory&gt;

    SSLEngine on
    SSLCertificateFile    /path/to/ssl/eliteali.com.crt
    SSLCertificateKeyFile /path/to/ssl/eliteali.com.key
&lt;/VirtualHost&gt;</div>

<p style="color:#888;font-size:12px">Then run:</p>
<div class="cmd">sudo a2enmod rewrite
sudo a2ensite edgecash
sudo systemctl reload apache2</div>

<h2>Fix: Nginx Config (if using Nginx)</h2>
<p style="color:#888;font-size:12px">Nginx ignores .htaccess. Use this server block instead:</p>
<div class="cmd">server {
    listen 443 ssl;
    server_name eliteali.com www.eliteali.com;
    root /path/to/edgecash;
    index index.php;

    ssl_certificate     /path/to/ssl/eliteali.com.crt;
    ssl_certificate_key /path/to/ssl/eliteali.com.key;

    # Block sensitive paths
    location ~ ^/(core|config\.php|migrate\.php) { return 403; }

    # Static assets pass-through
    location /assets/ { try_files $uri =404; }
    location /uploads/ { try_files $uri =404; }

    # Tracking shortcuts
    location ~ ^/go/([a-zA-Z0-9_-]+)/?$ {
        rewrite ^/go/(.+)$ /track/index.php?slug=$1 last;
    }
    location ~ ^/s/([a-zA-Z0-9_-]+)/?$ {
        rewrite ^/s/(.+)$ /track/index.php?smartlink=$1 last;
    }

    # Postback
    location ~ ^/p(ostback)?b?/?$ {
        rewrite ^ /postback/index.php last;
    }

    # API
    location ~ ^/api/v1/(.*)$ {
        rewrite ^/api/v1/(.*)$ /api/index.php?endpoint=$1 last;
    }

    # PHP processing
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.1-fpm.sock;  # adjust PHP version
    }

    # Catch-all — send panel routes to index.php
    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }
}</div>

<h2>Fix: cPanel Shared Hosting</h2>
<div class="box">
  If you're on cPanel shared hosting and .htaccess isn't working:<br><br>
  1. Go to <strong>cPanel → MultiPHP INI Editor</strong> — make sure PHP is active for your domain.<br>
  2. Go to <strong>cPanel → Indexes</strong> — disable directory listing.<br>
  3. In your <strong>File Manager</strong>, verify .htaccess is in the public_html root (or whichever folder the domain points to).<br>
  4. If still broken, contact your host and ask them to enable <code>mod_rewrite</code> and set <code>AllowOverride All</code> for your domain.
</div>

<p style="color:#ef4444;font-size:13px;margin-top:30px">
  ⚠️ <strong>DELETE this file after fixing!</strong> It exposes server information.
  <code>rm /path/to/edgecash/check_server.php</code>
</p>
</body>
</html>
