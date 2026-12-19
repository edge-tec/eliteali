<?php
// ── FAST-PATH TRACKING / POSTBACK / API ROUTING ──
// Ensures /go/{id}, /s/{slug}, /pb, /postback, and /api/v1/* work reliably on
// Apache, LiteSpeed, OpenLiteSpeed, Nginx, and PHP built-in server even when
// web-server rewrite rules forward all non-file requests to index.php.
$_earlyUri = trim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
if (file_exists(__DIR__ . '/config.php')) {
    if (preg_match('#^go/([a-zA-Z0-9_-]+)$#', $_earlyUri, $_m)) {
        $_GET['slug'] = $_m[1];
        require __DIR__ . '/track/index.php';
        exit;
    }
    if (preg_match('#^s/([a-zA-Z0-9_-]+)$#', $_earlyUri, $_m)) {
        $_GET['smartlink'] = $_m[1];
        require __DIR__ . '/track/index.php';
        exit;
    }
    if ($_earlyUri === 'pb' || $_earlyUri === 'postback') {
        require __DIR__ . '/postback/index.php';
        exit;
    }
    if (preg_match('#^api/v1/(.*)$#', $_earlyUri, $_m)) {
        $_GET['endpoint'] = $_m[1];
        require __DIR__ . '/api/index.php';
        exit;
    }
}

// Hardened session cookie flags before session_start()
if (session_status() === PHP_SESSION_NONE) {
    $_isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.cookie_httponly', '1');
    @session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'domain' => '',
        'secure' => $_isHttps, 'httponly' => true, 'samesite' => 'Lax',
    ]);
    session_start();
}

// Check if installed
if (!file_exists(__DIR__ . '/config.php') || !file_exists(__DIR__ . '/install/installed.lock')) {
    header('Location: install/install.php');
    exit;
}

require_once __DIR__ . '/config.php';

if (!defined('INSTALLED') || !INSTALLED) {
    header('Location: install/install.php');
    exit;
}

require_once __DIR__ . '/core/functions.php';
sendSecurityHeaders();
require_once __DIR__ . '/core/tracker.php';
require_once __DIR__ . '/core/fraud.php';
require_once __DIR__ . '/core/mailer.php';

// ── Enterprise SEO Engine Initializer & Dynamic Routes ──
SeoSpeedOptimizer::setSpeedHeaders();
SeoRedirectEngine::handleRedirects();

$uri = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$uri = $uri ?: '';

if ($uri === 'robots.txt') {
    SeoRobotsManager::handleRequest();
}

if ($uri === 'sitemap.xml' || preg_match('/^sitemap-[a-z0-9_-]+\.xml$/i', $uri)) {
    $type = ($uri === 'sitemap.xml') ? 'index' : str_replace(['sitemap-', '.xml'], '', $uri);
    SeoSitemapGenerator::handleRequest($type);
}

if ($uri === 'llms.txt' || $uri === 'llms-full.txt') {
    SeoAiEngine::handleLlmsTxtRequest($uri === 'llms-full.txt');
}

SeoSpeedOptimizer::startBuffer();

$segments = explode('/', $uri);
$section = $segments[0] ?? '';
$page = $segments[1] ?? '';
$action = $_GET['action'] ?? $_POST['action'] ?? '';

// ── LOGOUT ──
if ($section === 'logout') {
    $wasImpersonating = isset($_SESSION['impersonated_by']);
    $originalId = (int)($_SESSION['impersonated_by'] ?? 0);
    $returnUrl  = (string)($_SESSION['impersonate_return'] ?? '/admin/affiliates');
    $logoutUid = (int)($_SESSION['user_id'] ?? 0);
    if ($logoutUid && !$wasImpersonating) {
        try {
            require_once __DIR__ . '/core/migrations/v20261120_01_enterprise_2fa_audit.php';
            require_once __DIR__ . '/core/services/AuditService.php';
            run_migration_v20261120_01();
            $lu = db()->prepare("SELECT role FROM users WHERE id=? LIMIT 1");
            $lu->execute([$logoutUid]);
            $lRole = (string)($lu->fetchColumn() ?: 'user');
            if (in_array($lRole, ['admin', 'manager'], true)) {
                (new AuditService())->log($logoutUid, $lRole, 'auth.logout', 'user', (string)$logoutUid, null, null, 'User signed out');
            }
        } catch (Throwable $e) {}
    }

    if ($wasImpersonating && $originalId > 0) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['user_id'] = $originalId;
        session_write_close();
        redirect($returnUrl);
    }

    $_SESSION = [];
    session_destroy();
    header('Location: /');
    exit;
}

// ── IMPERSONATE EXIT ──
if ($uri === 'admin/impersonate-exit') {
    $originalId = (int)($_SESSION['impersonated_by'] ?? 0);
    $dest = (string)($_SESSION['impersonate_return'] ?? '/admin/affiliates');
    if ($originalId > 0) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['user_id'] = $originalId;
        try {
            $origRole = db()->prepare("SELECT role FROM users WHERE id=? LIMIT 1");
            $origRole->execute([$originalId]);
            if ($origRole->fetchColumn() === 'manager') {
                $dest = '/manager/affiliates';
            }
        } catch (Exception $e) {}
        session_write_close();
        redirect($dest);
    }
    $_SESSION = [];
    session_destroy();
    redirect('/?login=1');
}

// ── EMAIL VERIFICATION ──
if ($uri === 'verify-email') {
    $token = trim($_GET['token'] ?? '');
    $verifyMsg = '';
    if ($token) {
        try {
            $s = db()->prepare("SELECT id FROM users WHERE email_verification_token=? AND email_verified=0 LIMIT 1");
            $s->execute([$token]);
            $urow = $s->fetch();
            if ($urow) {
                db()->prepare("UPDATE users SET email_verified=1, email_verification_token=NULL WHERE id=?")->execute([$urow['id']]);
                $verifyMsg = 'success';
            } else {
                $verifyMsg = 'invalid';
            }
        } catch (Exception $e) { $verifyMsg = 'invalid'; }
    }
    // Render simple verification result page
    $siteName = setting('site_name', 'mailszo.com');
    $verifyDefaultTheme = in_array($_COOKIE['pref_theme'] ?? '', ['dark','light']) ? $_COOKIE['pref_theme'] : (in_array(setting('default_theme','dark'), ['dark','light']) ? setting('default_theme','dark') : 'dark');
    $authLogo = setting('login_logo_path', '') ?: setting('logo_path', '') ?: setting('site_logo_path', '');
    $authFavicon = setting('favicon_path', '/assets/img/favicon.png?v=20261206');
    $authLogoHtml = ($authLogo && file_exists($_SERVER['DOCUMENT_ROOT'] . $authLogo))
        ? '<img src="' . e($authLogo) . '" alt="' . e($siteName) . '" style="max-height:60px;margin-bottom:12px' . ($verifyDefaultTheme === 'dark' ? ';filter:brightness(0) invert(1)' : '') . '">'
        : '<h1>' . e($siteName) . '</h1>';
    echo '<!DOCTYPE html><html lang="en" data-theme="' . e($verifyDefaultTheme) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Email Verified — ' . e($siteName) . '</title>';
    if ($authFavicon) echo '<link rel="icon" href="' . e($authFavicon) . '">';
    echo '<link rel="stylesheet" href="/assets/css/style.css?v=5.1"></head><body class="theme-' . e($verifyDefaultTheme) . ' login-bg-themed">';
    echo '<div class="login-page"><div class="login-card"><div class="login-logo">' . $authLogoHtml . '</div>';
    if ($verifyMsg === 'success') {
        echo '<div class="alert alert-success">Your email has been verified! You can now <a href="/">sign in</a>.</div>';
    } else {
        echo '<div class="alert alert-danger">Invalid or expired verification link. Please register again or contact support.</div>';
    }
    echo '<p style="text-align:center;margin-top:20px"><a href="/" style="color:var(--purple-light)">Back to Sign In</a></p></div></div></body></html>';
    exit;
}

// ── 2FA VERIFY ──
if ($uri === 'login/2fa') {
    require_once __DIR__ . '/core/migrations/v20261120_01_enterprise_2fa_audit.php';
    require_once __DIR__ . '/core/services/TwoFactorService.php';
    try { run_migration_v20261120_01(); } catch (Exception $e) {}

    $pendingId = (int)($_SESSION['pending_2fa_user_id'] ?? 0);
    if (!$pendingId) {
        redirect('/');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrf($_POST['csrf'] ?? '')) {
            $twoFaError = 'Invalid security token. Please refresh and try again.';
        } else {
            $code = trim((string)($_POST['code'] ?? ''));
            $tfa = new TwoFactorService();
            $ip = getClientIP();
            $res = $tfa->verifyLoginChallenge($pendingId, $code, $ip);
            if ($res['ok']) {
                $s = db()->prepare("SELECT * FROM users WHERE id=? LIMIT 1");
                $s->execute([$pendingId]);
                $u2 = $s->fetch();
                if ($u2) {
                    session_regenerate_id(true);
                    unset($_SESSION['pending_2fa_user_id']);
                    $_SESSION['user_id'] = $u2['id'];
                    $_SESSION['auth_verified_at'] = time();
                    if (!empty($_POST['trust_device'])) {
                        $devToken = $tfa->createTrustedDevice((int)$u2['id'], $ip, $_SERVER['HTTP_USER_AGENT'] ?? '');
                        $isHttpsCookie = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
                            || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
                            || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
                        setcookie(TwoFactorService::TRUSTED_DEVICE_COOKIE, $devToken, [
                            'expires'  => time() + (TwoFactorService::TRUSTED_DEVICE_DAYS * 86400),
                            'path'     => '/',
                            'secure'   => $isHttpsCookie,
                            'httponly' => true,
                            'samesite' => 'Lax',
                        ]);
                    }
                    $tfa->detectSuspiciousLogin($u2, $ip, $_SERVER['HTTP_USER_AGENT'] ?? '');
                    db()->prepare("UPDATE users SET last_login=NOW(), last_login_ip=? WHERE id=?")->execute([$ip, $u2['id']]);
                    logLogin($u2['id'], 'success');
                    if (in_array($u2['role'], ['admin', 'manager'], true)) {
                        (new AuditService())->log((int)$u2['id'], $u2['role'], 'auth.login_2fa', 'user', (string)$u2['id'], null, ['method' => $res['method']], '2FA login verified');
                    }
                    $roleDestMap = ['admin' => '/admin', 'affiliate' => '/affiliate', 'advertiser' => '/advertiser', 'manager' => '/manager'];
                    redirect($roleDestMap[$u2['role']] ?? '/');
                }
            }
            $twoFaError = $res['error'] ?? 'Invalid code. Please try again.';
        }
    }
    $siteName = setting('site_name', 'mailszo.com');
    $twoFaTheme = in_array($_COOKIE['pref_theme'] ?? '', ['dark','light']) ? $_COOKIE['pref_theme'] : (in_array(setting('default_theme','dark'), ['dark','light']) ? setting('default_theme','dark') : 'dark');
    $twoFaLogo = setting('login_logo_path', '') ?: setting('logo_path', '') ?: setting('site_logo_path', '');
    $twoFaFavicon = setting('favicon_path', '/assets/img/favicon.png?v=20261206');
    $twoFaLogoHtml = ($twoFaLogo && file_exists($_SERVER['DOCUMENT_ROOT'] . $twoFaLogo))
        ? '<img src="' . e($twoFaLogo) . '" alt="' . e($siteName) . '" style="max-height:60px;margin-bottom:12px' . ($twoFaTheme === 'dark' ? ';filter:brightness(0) invert(1)' : '') . '">'
        : '<h1>' . e($siteName) . '</h1>';
    echo '<!DOCTYPE html><html lang="en" data-theme="' . e($twoFaTheme) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Two-Factor Auth — ' . e($siteName) . '</title>';
    if ($twoFaFavicon) echo '<link rel="icon" href="' . e($twoFaFavicon) . '">';
    echo '<link rel="stylesheet" href="/assets/css/style.css?v=5.1"></head><body class="theme-' . e($twoFaTheme) . ' login-bg-themed">';
    echo '<div class="login-page"><div class="login-card"><div class="login-logo">' . $twoFaLogoHtml . '<p>Enter your authenticator or recovery code</p></div>';
    if (!empty($twoFaError)) echo '<div class="alert alert-danger">' . e($twoFaError) . '</div>';
    echo '<form method="POST" action="/login/2fa" data-loading>';
    echo '<input type="hidden" name="csrf" value="' . csrfToken() . '">';
    echo '<div class="form-group"><label>6-Digit OTP or Recovery Code</label><input type="text" name="code" class="form-control" placeholder="000000 or XXXX-XXXX" maxlength="12" autocomplete="one-time-code" required autofocus style="font-size:20px;letter-spacing:4px;text-align:center"></div>';
    echo '<div class="form-group" style="display:flex;align-items:center;gap:8px;font-size:13px"><input type="checkbox" id="trust_device" name="trust_device" value="1"><label for="trust_device" style="margin:0;cursor:pointer">Trust this device for 30 days</label></div>';
    echo '<button type="submit" class="btn btn-primary btn-block btn-lg">Verify</button>';
    echo '</form><p style="text-align:center;margin-top:16px;font-size:12px;color:var(--text-muted)">Supports Google Authenticator, Microsoft Authenticator, or a single-use backup recovery code.</p>';
    echo '<p style="text-align:center;margin-top:12px"><a href="/" style="color:var(--purple-light);font-size:13px">← Back to Sign In</a></p>';
    echo '</div></div><script src="/assets/js/app.js"></script></body></html>';
    exit;
}

// ── FORGOT PASSWORD ──
if ($uri === 'forgot-password') {
    $forgotMsg = '';
    $forgotError = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $email = trim($_POST['email'] ?? '');
        if (!verifyCsrf($_POST['csrf'] ?? '')) {
            $forgotError = 'Invalid security token. Please refresh and try again.';
        } elseif (checkLoginRateLimit(getClientIP())) {
            $forgotError = 'Too many requests. Please wait a few minutes before trying again.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $forgotError = 'Please enter a valid email address.';
        } else {
            // Lazy add columns if not exist
            try {
                $userCols = db()->query("SHOW COLUMNS FROM `users`")->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array('password_reset_token', $userCols, true)) {
                    db()->exec("ALTER TABLE `users` ADD COLUMN `password_reset_token` VARCHAR(64) DEFAULT NULL");
                }
                if (!in_array('password_reset_expires', $userCols, true)) {
                    db()->exec("ALTER TABLE `users` ADD COLUMN `password_reset_expires` DATETIME DEFAULT NULL");
                }
            } catch (Exception $e) {}

            $s = db()->prepare("SELECT * FROM users WHERE email=? LIMIT 1");
            $s->execute([$email]);
            $u = $s->fetch();
            if ($u) {
                $token = bin2hex(random_bytes(32));
                $expires = date('Y-m-d H:i:s', time() + 3600);
                db()->prepare("UPDATE users SET password_reset_token=?, password_reset_expires=? WHERE id=?")->execute([$token, $expires, $u['id']]);
                Mailer::sendPasswordReset($u, $token);
            }
            // Always show success to prevent email enumeration
            $forgotMsg = 'If an account exists with that email, a password reset link has been sent.';
        }
    }
    $siteName = setting('site_name', 'mailszo.com');
    $theme = in_array($_COOKIE['pref_theme'] ?? '', ['dark','light']) ? $_COOKIE['pref_theme'] : (in_array(setting('default_theme','dark'), ['dark','light']) ? setting('default_theme','dark') : 'dark');
    $authLogo = setting('login_logo_path', '') ?: setting('logo_path', '') ?: setting('site_logo_path', '');
    $authFavicon = setting('favicon_path', '/assets/img/favicon.png?v=20261206');
    $authLogoHtml = ($authLogo && file_exists($_SERVER['DOCUMENT_ROOT'] . $authLogo))
        ? '<img src="' . e($authLogo) . '" alt="' . e($siteName) . '" style="max-height:60px;margin-bottom:12px' . ($theme === 'dark' ? ';filter:brightness(0) invert(1)' : '') . '">'
        : '<h1>' . e($siteName) . '</h1>';
    echo '<!DOCTYPE html><html lang="en" data-theme="' . e($theme) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Forgot Password — ' . e($siteName) . '</title>';
    if ($authFavicon) echo '<link rel="icon" href="' . e($authFavicon) . '">';
    echo '<link rel="stylesheet" href="/assets/css/style.css?v=5.1"></head><body class="theme-' . e($theme) . ' login-bg-themed">';
    echo '<div class="login-page"><div class="login-card"><div class="login-logo">' . $authLogoHtml . '<p>Reset your password</p></div>';
    if ($forgotError) echo '<div class="alert alert-danger">' . e($forgotError) . '</div>';
    if ($forgotMsg) echo '<div class="alert alert-success">' . e($forgotMsg) . '</div>';
    if (!$forgotMsg) {
        echo '<form method="POST" action="/forgot-password" data-loading>';
        echo '<input type="hidden" name="csrf" value="' . e(csrfToken()) . '">';
        echo '<div class="form-group"><label>Email Address</label><input type="email" name="email" class="form-control" placeholder="Enter your registered email" required autofocus></div>';
        echo '<button type="submit" class="btn btn-primary btn-block btn-lg">Send Reset Link</button></form>';
    }
    echo '<p style="text-align:center;margin-top:20px"><a href="/" style="color:var(--purple-light);font-size:13px">← Back to Sign In</a></p>';
    echo '</div></div><script src="/assets/js/app.js"></script></body></html>';
    exit;
}

// ── RESET PASSWORD ──
if ($uri === 'reset-password') {
    $token = $_GET['token'] ?? '';
    $resetError = '';
    $resetSuccess = false;

    // Check token validity
    $user = null;
    if ($token) {
        try {
            // Check if column exists first
            $userCols = db()->query("SHOW COLUMNS FROM `users`")->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('password_reset_token', $userCols, true)) {
                $s = db()->prepare("SELECT * FROM users WHERE password_reset_token=? AND password_reset_expires > NOW() LIMIT 1");
                $s->execute([$token]);
                $user = $s->fetch();
            }
        } catch (Exception $e) {}
    }

    if (!$user) {
        $resetError = 'Invalid or expired password reset link.';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $newPass = $_POST['password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';
        if (!verifyCsrf($_POST['csrf'] ?? '')) {
            $resetError = 'Invalid security token. Please reload the page and try again.';
        } elseif (strlen($newPass) < 8) {
            $resetError = 'Password must be at least 8 characters.';
        } elseif ($newPass !== $confirm) {
            $resetError = 'Passwords do not match.';
        } else {
            $hash = password_hash($newPass, PASSWORD_BCRYPT);
            db()->prepare("UPDATE users SET password=?, password_reset_token=NULL, password_reset_expires=NULL WHERE id=?")->execute([$hash, $user['id']]);
            $resetSuccess = true;
        }
    }

    $siteName = setting('site_name', 'mailszo.com');
    $theme = in_array($_COOKIE['pref_theme'] ?? '', ['dark','light']) ? $_COOKIE['pref_theme'] : (in_array(setting('default_theme','dark'), ['dark','light']) ? setting('default_theme','dark') : 'dark');
    $authLogo = setting('login_logo_path', '') ?: setting('logo_path', '') ?: setting('site_logo_path', '');
    $authFavicon = setting('favicon_path', '/assets/img/favicon.png?v=20261206');
    $authLogoHtml = ($authLogo && file_exists($_SERVER['DOCUMENT_ROOT'] . $authLogo))
        ? '<img src="' . e($authLogo) . '" alt="' . e($siteName) . '" style="max-height:60px;margin-bottom:12px' . ($theme === 'dark' ? ';filter:brightness(0) invert(1)' : '') . '">'
        : '<h1>' . e($siteName) . '</h1>';
    echo '<!DOCTYPE html><html lang="en" data-theme="' . e($theme) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Reset Password — ' . e($siteName) . '</title>';
    if ($authFavicon) echo '<link rel="icon" href="' . e($authFavicon) . '">';
    echo '<link rel="stylesheet" href="/assets/css/style.css?v=5.1"></head><body class="theme-' . e($theme) . ' login-bg-themed">';
    echo '<div class="login-page"><div class="login-card"><div class="login-logo">' . $authLogoHtml . '<p>Set a new password</p></div>';
    if ($resetError) echo '<div class="alert alert-danger">' . e($resetError) . '</div>';
    
    if ($resetSuccess) {
        echo '<div class="alert alert-success">Your password has been reset successfully.</div>';
        echo '<a href="/" class="btn btn-primary btn-block btn-lg" style="margin-top:16px;text-align:center">Sign In</a>';
    } elseif ($user) {
        echo '<form method="POST" action="/reset-password?token=' . urlencode($token) . '" data-loading>';
        echo '<input type="hidden" name="csrf" value="' . e(csrfToken()) . '">';
        echo '<div class="form-group"><label>New Password</label><input type="password" name="password" class="form-control" required autofocus></div>';
        echo '<div class="form-group"><label>Confirm Password</label><input type="password" name="confirm_password" class="form-control" required></div>';
        echo '<button type="submit" class="btn btn-primary btn-block btn-lg">Update Password</button></form>';
    }
    
    if (!$resetSuccess) {
        echo '<p style="text-align:center;margin-top:20px"><a href="/" style="color:var(--purple-light);font-size:13px">← Back to Sign In</a></p>';
    }
    echo '</div></div><script src="/assets/js/app.js"></script></body></html>';
    exit;
}

// ── LOGIN ──
if ($section === 'login' || ($section === '' && isset($_POST['login']))) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        // Turnstile verification
        if (setting('turnstile_enabled', '0') === '1') {
            $tsToken = $_POST['cf-turnstile-response'] ?? '';
            if (!verifyTurnstile($tsToken)) {
                $loginError = 'CAPTCHA verification failed. Please try again.';
            }
        }

        // Rate limiting / Brute force protection
        if (empty($loginError) && checkLoginRateLimit(getClientIP())) {
            $loginError = 'Too many failed login attempts. Please try again later.';
        }

        if (empty($loginError)) {
            // Fetch user regardless of status so we can show custom inactive message
            $s = db()->prepare("SELECT * FROM users WHERE (email=? OR username=?) LIMIT 1");
            $s->execute([$email, $email]);
            $user = $s->fetch();

            if ($user && password_verify($password, $user['password'])) {
                if ($user['status'] !== 'active') {
                    logLogin($user['id'], 'failed');
                    $loginError = '__pending__';
                } elseif (empty($user['email_verified']) && !empty($user['email_verification_token']) && setting('email_verification_required', '0') === '1') {
                    // Email not verified (and they have a token, so they are a new user)
                    $loginError = '__unverified__';
                } elseif (!empty($user['two_fa_enabled'])) {
                    require_once __DIR__ . '/core/migrations/v20261120_01_enterprise_2fa_audit.php';
                    require_once __DIR__ . '/core/services/TwoFactorService.php';
                    try { run_migration_v20261120_01(); } catch (Exception $e) {}
                    $tfa = new TwoFactorService();
                    $trustedCookie = $_COOKIE[TwoFactorService::TRUSTED_DEVICE_COOKIE] ?? null;
                    if ($tfa->isTrustedDevice((int)$user['id'], $trustedCookie)) {
                        session_regenerate_id(true);
                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['auth_verified_at'] = time();
                        $ip = getClientIP();
                        $tfa->detectSuspiciousLogin($user, $ip, $_SERVER['HTTP_USER_AGENT'] ?? '');
                        db()->prepare("UPDATE users SET last_login=NOW(), last_login_ip=? WHERE id=?")->execute([$ip, $user['id']]);
                        logLogin($user['id'], 'success');
                        if (in_array($user['role'], ['admin', 'manager'], true)) {
                            (new AuditService())->log((int)$user['id'], $user['role'], 'auth.login_trusted_device', 'user', (string)$user['id'], null, ['ip' => $ip], 'Signed in via trusted device');
                        }
                        $roleDestMap = ['admin' => '/admin', 'affiliate' => '/affiliate', 'advertiser' => '/advertiser', 'manager' => '/manager'];
                        redirect($roleDestMap[$user['role']] ?? '/');
                    }
                    // 2FA required — store pending state and redirect
                    $_SESSION['pending_2fa_user_id'] = $user['id'];
                    redirect('/login/2fa');
                } else {
                    require_once __DIR__ . '/core/migrations/v20261120_01_enterprise_2fa_audit.php';
                    require_once __DIR__ . '/core/services/TwoFactorService.php';
                    try { run_migration_v20261120_01(); } catch (Exception $e) {}
                    $tfa = new TwoFactorService();
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['auth_verified_at'] = time();
                    $ip = getClientIP();
                    $tfa->detectSuspiciousLogin($user, $ip, $_SERVER['HTTP_USER_AGENT'] ?? '');
                    db()->prepare("UPDATE users SET last_login=NOW(), last_login_ip=? WHERE id=?")->execute([$ip, $user['id']]);
                    logLogin($user['id'], 'success');
                    if (in_array($user['role'], ['admin', 'manager'], true)) {
                        (new AuditService())->log((int)$user['id'], $user['role'], 'auth.login', 'user', (string)$user['id'], null, ['ip' => $ip], 'Password sign-in');
                    }
                    // Enforce mandatory 2FA enrollment if configured for this role
                    if ($tfa->isRoleMandatory((string)$user['role'])) {
                        $_SESSION['require_2fa_enrollment'] = true;
                        redirect('/' . $user['role'] . '/security');
                    }
                    $roleDestMap = ['admin' => '/admin', 'affiliate' => '/affiliate', 'advertiser' => '/advertiser', 'manager' => '/manager'];
                    redirect($roleDestMap[$user['role']] ?? '/');
                }
            } else {
                logLogin($user ? $user['id'] : null, 'failed');
                $loginError = 'Invalid email/username or password.';
            }
        }
        $user = null;
    }
}

// ── REGISTER ──
if ($section === 'register') {
    // Load custom questions
    $regQuestions = [];
    try {
        $regQuestions = db()->query("SELECT * FROM registration_questions WHERE status='active' ORDER BY sort_order ASC, id ASC")->fetchAll();
    } catch (Exception $e) {}

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $regError = '';
        $username = trim($_POST['username'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        $role     = in_array($_POST['role'] ?? '', ['affiliate', 'advertiser']) ? $_POST['role'] : 'affiliate';
        $refCode  = trim($_POST['ref'] ?? $_GET['ref'] ?? '');
        $agreedTos = isset($_POST['agree_tos']);
        $agreedFraud = isset($_POST['agree_fraud']);
        $agreedAffiliate = isset($_POST['agree_affiliate']);
        $agreedRefund = isset($_POST['agree_refund']);

        // Turnstile verification on register
        if (setting('turnstile_enabled', '0') === '1') {
            $tsToken = $_POST['cf-turnstile-response'] ?? '';
            if (!verifyTurnstile($tsToken)) { $regError = 'CAPTCHA verification failed. Please try again.'; }
        }

        // Contact details: at least one required
        $hasTelegram = trim($_POST['telegram'] ?? '') !== '';
        $hasSkype    = trim($_POST['skype'] ?? '') !== '';
        $hasDiscord  = trim($_POST['discord'] ?? '') !== '';

        if (strlen($username) < 3) { $regError = 'Username must be at least 3 characters.'; }
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $regError = 'Invalid email address.'; }
        elseif (isDisposableEmail($email)) { $regError = 'Disposable email addresses are not allowed.'; }
        elseif (strlen($password) < 8) { $regError = 'Password must be at least 8 characters.'; }
        elseif ($password !== $confirmPassword) { $regError = 'Passwords do not match.'; }
        elseif (!$hasTelegram && !$hasSkype && !$hasDiscord) { $regError = 'Please provide at least one contact method (Telegram, Skype, or Discord).'; }
        elseif (!$agreedTos) { $regError = 'You must agree to the Terms of Service.'; }
        elseif (!$agreedFraud) { $regError = 'You must agree to the Anti-Fraud Policy.'; }
        elseif ($role === 'affiliate' && !$agreedAffiliate) { $regError = 'You must agree to the Affiliate Agreement.'; }
        elseif ($role === 'advertiser' && !$agreedRefund) { $regError = 'You must agree to the Refund Policy.'; }
        elseif (checkRegistrationRateLimit(getClientIP())) { $regError = 'You have exceeded the maximum number of registrations allowed from your IP address.'; }
        else {
            // Validate required custom questions
            foreach ($regQuestions as $q) {
                if ($q['required'] && empty(trim($_POST['rq_' . $q['id']] ?? ''))) {
                    $regError = 'Please answer: ' . $q['question'];
                    break;
                }
            }
        }

        if (!$regError) {
            // Pre-check uniqueness with specific field messages
            try {
                $dupCheck = db()->prepare("SELECT username, email FROM users WHERE username=? OR email=? LIMIT 1");
                $dupCheck->execute([$username, $email]);
                $existing = $dupCheck->fetch();
                if ($existing) {
                    if (strtolower($existing['username']) === strtolower($username)) {
                        $regError = 'This username is already taken. Please choose a different one.';
                    } else {
                        $regError = 'This email address is already registered. Please sign in or use a different email.';
                    }
                }
            } catch (Exception $e) {
                error_log('Registration dup-check error: ' . $e->getMessage());
            }
        }

        if (!$regError) {
            try {
                $referrerId = null;
                $assignedManagerId = null;
                $assignedViaDefault = false;
                if ($refCode) {
                    $rs = db()->prepare("SELECT id, role FROM users WHERE referral_code=? LIMIT 1");
                    $rs->execute([$refCode]);
                    $referrer = $rs->fetch();
                    if ($referrer) {
                        $referrerId = $referrer['id'];
                        if (($referrer['role'] ?? '') === 'manager' && $role === 'affiliate') {
                            $assignedManagerId = (int)$referrer['id'];
                        }
                    }
                }
                // Fallback to Default Account Manager if affiliate signed up without a manager recruit link
                if ($assignedManagerId === null && $role === 'affiliate') {
                    $defMgrId = (int)setting('default_manager_id', '0');
                    if ($defMgrId > 0) {
                        try {
                            $dmChk = db()->prepare("SELECT id FROM users WHERE id=? AND role='manager' AND status='active' LIMIT 1");
                            $dmChk->execute([$defMgrId]);
                            if ($dmChk->fetch()) {
                                $assignedManagerId = $defMgrId;
                                $assignedViaDefault = true;
                            }
                        } catch (Exception $e) {}
                    }
                }

                $needApproval = setting('require_affiliate_approval', '1') === '1';
                $myRefCode = strtoupper(substr(md5($username . time()), 0, 8));
                $emailVerifyRequired = setting('email_verification_required', '0') === '1';
                $verifyToken = $emailVerifyRequired ? bin2hex(random_bytes(32)) : null;

                // Ensure email-verification columns exist on `users`. Lazy-add when
                // missing so toggling "Require email verification" works on every
                // install — even ones where migrate.php has not been run.
                $hasVerifyCol = false;
                $hasTokenCol  = false;
                try {
                    $userCols = db()->query("SHOW COLUMNS FROM `users`")->fetchAll(PDO::FETCH_COLUMN);
                    $hasVerifyCol = in_array('email_verified', $userCols, true);
                    $hasTokenCol  = in_array('email_verification_token', $userCols, true);
                    if (!$hasVerifyCol) {
                        try {
                            db()->exec("ALTER TABLE `users` ADD COLUMN `email_verified` TINYINT(1) NOT NULL DEFAULT 0");
                            $hasVerifyCol = true;
                        } catch (Exception $e) {
                            error_log('[register] add email_verified column failed: ' . $e->getMessage());
                        }
                    }
                    if (!$hasTokenCol) {
                        try {
                            db()->exec("ALTER TABLE `users` ADD COLUMN `email_verification_token` VARCHAR(64) DEFAULT NULL");
                            $hasTokenCol = true;
                        } catch (Exception $e) {
                            error_log('[register] add email_verification_token column failed: ' . $e->getMessage());
                        }
                    }
                } catch (Exception $e) {
                    error_log('[register] SHOW COLUMNS users failed: ' . $e->getMessage());
                }

                // Build insert. Verification columns are appended only when they
                // exist on disk; without the token column we can't store the
                // verification link, so degrade gracefully and fall through to
                // the welcome / pending-approval flow instead.
                $cols = ['username','email','password','role','status','api_key','ip_registered','referral_code','referred_by'];
                $vals = [
                    $username, $email, password_hash($password, PASSWORD_BCRYPT), $role,
                    $needApproval ? 'pending' : 'active', generateApiKey(), getClientIP(),
                    $myRefCode, $referrerId,
                ];
                if ($assignedManagerId !== null && in_array('manager_id', $userCols ?? [], true)) {
                    $cols[] = 'manager_id';
                    $vals[] = $assignedManagerId;
                }
                if ($hasVerifyCol) {
                    $cols[] = 'email_verified';
                    $vals[] = $emailVerifyRequired ? 0 : 1;
                }
                if ($hasTokenCol) {
                    $cols[] = 'email_verification_token';
                    $vals[] = $verifyToken;
                } else {
                    $verifyToken = null;
                    $emailVerifyRequired = false;
                }

                // Add profile + extended registration fields if columns exist
                $profileFields = [
                    'first_name'           => trim($_POST['first_name'] ?? ''),
                    'last_name'            => trim($_POST['last_name'] ?? ''),
                    'company'              => trim($_POST['company'] ?? ''),
                    'country'              => trim($_POST['country'] ?? ''),
                    'skype'                => trim($_POST['skype'] ?? ''),
                    'telegram'             => trim($_POST['telegram'] ?? ''),
                    'phone'                => trim($_POST['phone'] ?? ''),
                    'street_address'       => trim($_POST['street_address'] ?? ''),
                    'discord'              => trim($_POST['discord'] ?? ''),
                    'target_geos'          => trim($_POST['target_geos'] ?? ''),
                    'traffic_sources'      => implode(', ', array_map('trim', (array)($_POST['traffic_sources'] ?? []))),
                    'traffic_volume'       => trim($_POST['traffic_volume'] ?? ''),
                    'portfolio_url'        => trim($_POST['portfolio_url'] ?? ''),
                    'marketing_experience' => trim($_POST['marketing_experience'] ?? ''),
                    'heard_about'          => trim($_POST['heard_about'] ?? ''),
                    'primary_industry'     => trim($_POST['primary_industry'] ?? ''),
                    'monthly_budget'       => trim($_POST['monthly_budget'] ?? ''),
                ];
                foreach ($profileFields as $col => $val) {
                    if ($val === '') continue;
                    try {
                        db()->query("SELECT `$col` FROM users LIMIT 0");
                    } catch (Exception $e) {
                        // Column doesn't exist — try to add advertiser-specific ones
                        if (in_array($col, ['primary_industry', 'monthly_budget'])) {
                            try { db()->exec("ALTER TABLE users ADD COLUMN `$col` VARCHAR(100) DEFAULT NULL"); } catch (Exception $e2) { continue; }
                        } else { continue; }
                    }
                    $cols[] = $col;
                    $vals[] = $val;
                }

                $placeholders = implode(',', array_fill(0, count($cols), '?'));
                $s = db()->prepare("INSERT INTO users (" . implode(',', $cols) . ") VALUES ($placeholders)");
                $s->execute($vals);
                $newUserId = (int)db()->lastInsertId();

                // Notify manager automatically when an affiliate is assigned via recruit link or default manager setting
                if ($assignedManagerId !== null) {
                    try {
                        $notifTitle = $assignedViaDefault ? 'New Affiliate Assigned (Default)' : 'New Recruited Affiliate';
                        $recMsg = $assignedViaDefault
                            ? ('Affiliate @' . $username . ' (' . $email . ') just registered and was automatically assigned to you as the default account manager.')
                            : ('Affiliate @' . $username . ' (' . $email . ') just registered using your recruit link and has been assigned to you.');
                        notify($assignedManagerId, $notifTitle, $recMsg, 'success');
                        sendManagerTelegramAlert($assignedManagerId, $notifTitle, $recMsg);
                    } catch (Exception $e) {}
                }

                // Save custom question answers
                foreach ($regQuestions as $q) {
                    $ans = trim($_POST['rq_' . $q['id']] ?? '');
                    if ($ans !== '') {
                        try {
                            db()->prepare("INSERT INTO user_registration_answers (user_id, question_id, answer) VALUES (?,?,?)")->execute([$newUserId, $q['id'], $ans]);
                        } catch (Exception $e) {}
                    }
                }

                $newUser = ['id' => $newUserId, 'username' => $username, 'email' => $email];

                // Send email verification if required.
                // The mailer returns false when SMTP is not configured or sending
                // fails — surface that to the user so they don't wait for an email
                // that will never arrive, and write a clear log line for the admin.
                if ($emailVerifyRequired && $verifyToken) {
                    $mailerOk = false;
                    try {
                        $mailerOk = Mailer::sendEmailVerification($newUser, $verifyToken);
                    } catch (Throwable $e) {
                        error_log('[register] sendEmailVerification threw: ' . $e->getMessage());
                    }
                    if ($mailerOk) {
                        $regSuccess = 'Account created! Please check your email to verify your address before signing in.';
                    } else {
                        error_log('[register] verification email failed for user_id=' . $newUserId . ' email=' . $email . ' — check SMTP settings in Admin → Settings → SMTP / Email');
                        $regSuccess = 'Account created, but the verification email could not be sent. Please contact support so they can verify your address.';
                    }
                } elseif (setting('registration_email', '1') === '1') {
                    try { Mailer::sendWelcome($newUser); } catch (Exception $e) {}
                    $regSuccess = $needApproval ? 'Account created! Please wait for admin approval.' : 'Account created! You can now log in.';
                } else {
                    $regSuccess = $needApproval ? 'Account created! Please wait for admin approval.' : 'Account created! You can now log in.';
                }
                // Always send registration-received notification (separate from welcome email)
                if (!$emailVerifyRequired) {
                    try { Mailer::sendRegistration($newUser); } catch (Exception $e) {}
                }
            } catch (PDOException $e) {
                error_log('Registration error: ' . $e->getMessage());
                $msg = $e->getMessage();
                if (stripos($msg, 'username') !== false) {
                    $regError = 'This username is already taken. Please choose a different one.';
                } elseif (stripos($msg, 'email') !== false) {
                    $regError = 'This email address is already registered.';
                } elseif (stripos($msg, 'Duplicate') !== false || $e->getCode() == 23000) {
                    $regError = 'Username or email already taken.';
                } else {
                    $regError = 'Registration failed. Please try again or contact support.';
                }
            }
        }
    }
}

// ── THEME CHANGE (AJAX) ──
if ($uri === 'api/set-theme' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = currentUser();
    if ($user) {
        $theme = ($_POST['theme'] ?? 'dark') === 'light' ? 'light' : 'dark';
        try {
            db()->prepare("UPDATE users SET theme=? WHERE id=?")->execute([$theme, $user['id']]);
        } catch (Exception $e) {}
    }
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
    exit;
}

// ── CHAT AJAX ──
if ($uri === 'api/chat/send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = currentUser();
    if (!$user) { http_response_code(403); exit; }
    $msg = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 2000);
    if ($msg) {
        // Find admin to receive
        $adminStmt = db()->prepare("SELECT id FROM users WHERE role='admin' LIMIT 1");
        $adminStmt->execute();
        $admin = $adminStmt->fetch();
        $receiverId = $admin ? $admin['id'] : null;

        $ins = db()->prepare("INSERT INTO chat_messages (sender_id, receiver_id, room, message) VALUES (?,?,?,?)");
        $ins->execute([$user['id'], $receiverId, 'support_' . $user['id'], $msg]);
    }
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
    exit;
}

if ($uri === 'api/admin-chat/send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = currentUser();
    if (!$user || $user['role'] !== 'admin') { http_response_code(403); exit; }
    if (file_exists(__DIR__ . '/core/services/AdminRbacService.php')) {
        require_once __DIR__ . '/core/services/AdminRbacService.php';
        if (!(new AdminRbacService())->hasPermission($user, 'communications')) { http_response_code(403); exit; }
    }
    $roomUserId = (int)($_GET['room_user'] ?? $_POST['_room_user'] ?? 0);
    $msg = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 2000);
    if ($msg && $roomUserId) {
        $ins = db()->prepare("INSERT INTO chat_messages (sender_id, receiver_id, room, message) VALUES (?,?,?,?)");
        $ins->execute([$user['id'], $roomUserId, 'support_' . $roomUserId, $msg]);
    }
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
    exit;
}

if ($uri === 'api/manager-chat/send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = currentUser();
    if (!$user || !in_array($user['role'], ['manager', 'admin'], true)) { http_response_code(403); exit; }
    if ($user['role'] === 'admin' && file_exists(__DIR__ . '/core/services/AdminRbacService.php')) {
        require_once __DIR__ . '/core/services/AdminRbacService.php';
        if (!(new AdminRbacService())->hasPermission($user, 'communications')) { http_response_code(403); exit; }
    }
    $roomUserId = (int)($_GET['room_user'] ?? $_POST['room_user'] ?? 0);
    $msg = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 2000);
    if ($msg && $roomUserId) {
        if ($user['role'] === 'manager') {
            $chk = db()->prepare("SELECT id FROM users WHERE id=? AND manager_id=? LIMIT 1");
            $chk->execute([$roomUserId, $user['id']]);
            if (!$chk->fetch()) { http_response_code(403); exit; }
        }
        $ins = db()->prepare("INSERT INTO chat_messages (sender_id, receiver_id, room, message) VALUES (?,?,?,?)");
        $ins->execute([$user['id'], $roomUserId, 'support_' . $roomUserId, $msg]);
        notify($roomUserId, 'New Message from Manager', mb_substr($msg, 0, 120), 'info');
    }
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
    exit;
}

if ($uri === 'api/chat/messages' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = currentUser();
    if (!$user) { http_response_code(403); exit; }
    $requestedUser = (int)($_GET['room_user'] ?? 0);
    if ($user['role'] === 'admin') {
        if (file_exists(__DIR__ . '/core/services/AdminRbacService.php')) {
            require_once __DIR__ . '/core/services/AdminRbacService.php';
            if (!(new AdminRbacService())->hasPermission($user, 'communications')) { http_response_code(403); exit; }
        }
        $room = 'support_' . $requestedUser;
    } elseif ($user['role'] === 'manager' && $requestedUser > 0 && $requestedUser !== (int)$user['id']) {
        $chk = db()->prepare("SELECT id FROM users WHERE id=? AND manager_id=? LIMIT 1");
        $chk->execute([$requestedUser, $user['id']]);
        if (!$chk->fetch()) { http_response_code(403); exit; }
        $room = 'support_' . $requestedUser;
    } else {
        $room = 'support_' . $user['id'];
    }
    $since = (int)($_GET['since'] ?? 0);
    $msgs = db()->prepare("SELECT cm.*, u.username, u.role FROM chat_messages cm JOIN users u ON u.id=cm.sender_id WHERE cm.room=? AND cm.id>? ORDER BY cm.created_at ASC LIMIT 50");
    $msgs->execute([$room, $since]);
    // Mark as read
    if ($user['role'] === 'manager' && $requestedUser > 0 && $requestedUser !== (int)$user['id']) {
        db()->prepare("UPDATE chat_messages SET is_read=1 WHERE room=? AND sender_id=?")->execute([$room, $requestedUser]);
    } else {
        db()->prepare("UPDATE chat_messages SET is_read=1 WHERE room=? AND receiver_id=?")->execute([$room, $user['id']]);
    }
    header('Content-Type: application/json');
    echo json_encode($msgs->fetchAll());
    exit;
}

// ── MANAGER PAYMENT RECEIPT ──
if ($uri === 'manager/payment-receipt') {
    $user = currentUser();
    if (!$user || !in_array($user['role'], ['manager', 'admin'])) { http_response_code(403); exit; }
    if ($user['role'] === 'admin' && file_exists(__DIR__ . '/core/services/AdminRbacService.php')) {
        require_once __DIR__ . '/core/services/AdminRbacService.php';
        if (!(new AdminRbacService())->hasPermission($user, 'payouts')) { http_response_code(403); exit; }
    }
    require_once __DIR__ . '/core/functions.php';
sendSecurityHeaders();
    $id = (int)($_GET['id'] ?? 0);
    $isAdmin = $user['role'] === 'admin' ? 1 : 0;
    $s = db()->prepare("SELECT pr.*, u.username, u.email, u.first_name, u.last_name FROM manager_payment_requests pr LEFT JOIN users u ON u.id=pr.manager_id WHERE pr.id=? AND (pr.manager_id=? OR ?=1)");
    $s->execute([$id, $user['id'], $isAdmin]);
    $payment = $s->fetch();
    if (!$payment) { http_response_code(404); echo 'Payment not found.'; exit; }
    $manager = ['username' => $payment['username'], 'email' => $payment['email']];
    echo generatePaymentReceiptHtml($payment, $manager, 'manager');
    exit;
}

// ── AFFILIATE PAYMENT RECEIPT (no admin auth needed, scoped to own payments) ──
if ($uri === 'affiliate/payment-receipt') {
    $user = currentUser();
    if (!$user || !in_array($user['role'], ['affiliate', 'admin'])) { http_response_code(403); exit; }
    require_once __DIR__ . '/core/functions.php';
sendSecurityHeaders();
    $id = (int)($_GET['id'] ?? 0);
    $s = db()->prepare("SELECT pr.*, u.username, u.email, u.first_name, u.last_name FROM payment_requests pr LEFT JOIN users u ON u.id=pr.affiliate_id WHERE pr.id=? AND (pr.affiliate_id=? OR ?=1)");
    $isAdmin = $user['role'] === 'admin' ? 1 : 0;
    $s->execute([$id, $user['id'], $isAdmin]);
    $payment = $s->fetch();
    if (!$payment) { http_response_code(404); echo 'Payment not found.'; exit; }
    $affiliate = ['username' => $payment['username'], 'email' => $payment['email']];
    echo generatePaymentReceiptHtml($payment, $affiliate, 'affiliate');
    exit;
}

// ── PRELANDER ──
if ($section === 'prelander') {
    $prelanderId = (int)($_GET['prelander_id'] ?? 0);
    $offerId     = (int)($_GET['offer_id'] ?? 0);
    $clickId     = (int)($_GET['cid'] ?? 0);
    $nextUrl     = '';

    // Resolve offer + prelander from click record
    if ($clickId) {
        try {
            $s = db()->prepare("SELECT c.offer_id, c.lp_url, o.prelander_id FROM clicks c JOIN offers o ON c.offer_id = o.id WHERE c.id = ? LIMIT 1");
            $s->execute([$clickId]);
            $cr = $s->fetch();
            if ($cr) { $offerId = (int)$cr['offer_id']; $nextUrl = $cr['lp_url'] ?? ''; $prelanderId = (int)($cr['prelander_id'] ?? 0); }
        } catch (Exception $e) {}
    }

    // Preview mode: load by prelander_id directly (admin preview only)
    if ($page === 'preview' && $prelanderId) {
        try {
            $s = db()->prepare("SELECT * FROM prelander_templates WHERE id=? LIMIT 1");
            $s->execute([$prelanderId]);
            $tpl = $s->fetch();
            if ($tpl) {
                $html = $tpl['html_content'];
                $html = str_replace(['{{offer_name}}','{{payout}}','{{payout_type}}','{{cta_url}}','{{affiliate_id}}','{{site_name}}'],
                    ['[Offer Name Preview]','$50.00','CPA','#','0', setting('site_name','mailszo.com')], $html);
                echo $html;
                exit;
            }
        } catch (Exception $e) {}
        header('Location: /admin/prelanders'); exit;
    }

    if (!$offerId && !$prelanderId) { header('Location: /'); exit; }

    // Load offer + prelander
    try {
        if ($offerId) {
            $s = db()->prepare("SELECT o.*, pt.html_content as pl_html FROM offers o LEFT JOIN prelander_templates pt ON o.prelander_id = pt.id WHERE o.id = ? AND o.status='active' LIMIT 1");
            $s->execute([$offerId]);
        } else {
            $s = db()->prepare("SELECT '' as name, 0 as payout, 'CPA' as payout_type, pt.html_content as pl_html FROM prelander_templates pt WHERE pt.id = ? AND pt.status='active' LIMIT 1");
            $s->execute([$prelanderId]);
        }
        $offer = $s->fetch();
    } catch (Exception $e) { $offer = null; }

    if (!$offer || empty($offer['pl_html'])) {
        if ($nextUrl) { header('Location: ' . $nextUrl); exit; }
        header('Location: /'); exit;
    }

    // Replace tokens and serve
    $siteName = setting('site_name', 'mailszo.com');
    $html = $offer['pl_html'];
    $html = str_replace('{{offer_name}}',  htmlspecialchars($offer['name'] ?? '', ENT_QUOTES), $html);
    $html = str_replace('{{payout}}',      '$' . number_format((float)($offer['payout'] ?? 0), 2), $html);
    $html = str_replace('{{payout_type}}', htmlspecialchars($offer['payout_type'] ?? 'CPA', ENT_QUOTES), $html);
    $html = str_replace('{{cta_url}}',     htmlspecialchars($nextUrl ?: '#', ENT_QUOTES), $html);
    $html = str_replace('{{affiliate_id}}',htmlspecialchars((string)(currentUser()['id'] ?? 0), ENT_QUOTES), $html);
    $html = str_replace('{{site_name}}',   htmlspecialchars($siteName, ENT_QUOTES), $html);
    echo $html;
    exit;
}

// ── PUBLIC: TERMS OF SERVICE (no login required) ──
if ($uri === 'terms-of-service' || $uri === 'terms') {
    if (file_exists(__DIR__ . '/terms-of-service.php')) {
        require __DIR__ . '/terms-of-service.php';
    } else {
        http_response_code(404);
        echo '<h1>Terms of Service page not found.</h1>';
    }
    exit;
}

// ── PUBLIC: PRIVACY POLICY (no login required) ──
if ($uri === 'privacy-policy' || $uri === 'privacy') {
    if (file_exists(__DIR__ . '/privacy-policy.php')) {
        require __DIR__ . '/privacy-policy.php';
    } else {
        http_response_code(404);
        echo '<h1>Privacy Policy page not found.</h1>';
    }
    exit;
}

// ── PUBLIC: AFFILIATE AGREEMENT (no login required) ──
if ($uri === 'affiliate-agreement' || $uri === 'agreement') {
    if (file_exists(__DIR__ . '/affiliate-agreement.php')) {
        require __DIR__ . '/affiliate-agreement.php';
    } else {
        http_response_code(404);
        echo '<h1>Affiliate Agreement page not found.</h1>';
    }
    exit;
}

// ── PUBLIC: ANTI-FRAUD POLICY (no login required) ──
if ($uri === 'anti-fraud-policy' || $uri === 'anti-fraud') {
    if (file_exists(__DIR__ . '/anti-fraud-policy.php')) {
        require __DIR__ . '/anti-fraud-policy.php';
    } else {
        http_response_code(404);
        echo '<h1>Anti-Fraud Policy page not found.</h1>';
    }
    exit;
}

// ── PUBLIC: GDPR COMPLIANCE POLICY (no login required) ──
if ($uri === 'gdpr-compliance-policy' || $uri === 'gdpr') {
    if (file_exists(__DIR__ . '/gdpr-compliance-policy.php')) {
        require __DIR__ . '/gdpr-compliance-policy.php';
    } else {
        http_response_code(404);
        echo '<h1>GDPR Compliance Policy page not found.</h1>';
    }
    exit;
}

// ── PUBLIC: REFUND & PAYMENT POLICY (no login required) ──
if ($uri === 'refund-payment-policy' || $uri === 'refund') {
    if (file_exists(__DIR__ . '/refund-payment-policy.php')) {
        require __DIR__ . '/refund-payment-policy.php';
    } else {
        http_response_code(404);
        echo '<h1>Refund & Payment Policy page not found.</h1>';
    }
    exit;
}

// ── PUBLIC: COOKIE POLICY (no login required) ──
if ($uri === 'cookie-policy' || $uri === 'cookie') {
    if (file_exists(__DIR__ . '/cookie-policy.php')) {
        require __DIR__ . '/cookie-policy.php';
    } else {
        http_response_code(404);
        echo '<h1>Cookie Policy page not found.</h1>';
    }
    exit;
}

// ── PUBLIC: DASHBOARD DISCLAIMERS (no login required) ──
if ($uri === 'dashboard-disclaimers') {
    if (file_exists(__DIR__ . '/dashboard-disclaimers.php')) {
        require __DIR__ . '/dashboard-disclaimers.php';
    } else {
        http_response_code(404);
        echo '<h1>Dashboard Disclaimers page not found.</h1>';
    }
    exit;
}

// ── ROUTING ──
$user = currentUser();
if ($user) {
    if ($section === '' || $section === 'login') {
        $roleDestMap = ['admin' => '/admin', 'affiliate' => '/affiliate', 'advertiser' => '/advertiser', 'manager' => '/manager'];
        redirect($roleDestMap[$user['role']] ?? '/');
    }
}

// Require auth for panel sections
$protectedSections = ['admin', 'affiliate', 'advertiser', 'manager'];
if (in_array($section, $protectedSections)) {
    if (!$user) redirect('/?login=1');
    if ($section === 'admin' && $user['role'] !== 'admin') redirect('/');
    if ($section === 'advertiser' && !in_array($user['role'], ['admin', 'advertiser'])) redirect('/');
    if ($section === 'affiliate' && !in_array($user['role'], ['admin', 'affiliate'])) redirect('/');
    if ($section === 'manager' && !in_array($user['role'], ['admin', 'manager'])) redirect('/');
}

// ── ADMIN: IMPERSONATE ──
if ($section === 'admin' && $page === 'impersonate' && isset($_GET['id'])) {
    if (!$user || $user['role'] !== 'admin') redirect('/');
    if (file_exists(__DIR__ . '/core/services/AdminRbacService.php')) {
        require_once __DIR__ . '/core/services/AdminRbacService.php';
        if (!(new AdminRbacService())->hasPermission($user, 'users')) {
            flash('danger', 'Access denied: your staff role cannot impersonate accounts.');
            redirect('/admin');
        }
    }
    $targetId = (int)$_GET['id'];
    $ts = db()->prepare("SELECT * FROM users WHERE id=? AND role IN ('affiliate','advertiser','manager') LIMIT 1");
    $ts->execute([$targetId]);
    $target = $ts->fetch();
    if ($target) {
        $adminId = (int)$user['id'];
        $returnMap = ['affiliate' => '/admin/affiliates', 'advertiser' => '/admin/advertisers', 'manager' => '/admin/managers'];
        $roleDestMap = ['affiliate' => '/affiliate', 'advertiser' => '/advertiser', 'manager' => '/manager'];
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['user_id'] = $targetId;
        $_SESSION['impersonated_by'] = $adminId;
        $_SESSION['impersonate_return'] = $returnMap[$target['role']] ?? '/admin/affiliates';
        try { logLogin($targetId, 'success', $adminId); } catch (Throwable $e) {}
        session_write_close();
        redirect($roleDestMap[$target['role']] ?? '/affiliate');
    }
    flash('danger', 'Target account not found.');
    redirect('/admin/affiliates');
}

// ── MANAGER: IMPERSONATE ASSIGNED AFFILIATE ──
if ($section === 'manager' && $page === 'impersonate' && isset($_GET['id'])) {
    if (!$user || !in_array($user['role'], ['manager', 'admin'], true)) redirect('/');
    if ($user['role'] === 'admin' && file_exists(__DIR__ . '/core/services/AdminRbacService.php')) {
        require_once __DIR__ . '/core/services/AdminRbacService.php';
        if (!(new AdminRbacService())->hasPermission($user, 'users')) {
            flash('danger', 'Access denied: your staff role cannot impersonate accounts.');
            redirect('/admin');
        }
    }
    if (!managerHasPerm($user, 'impersonate_affiliates')) {
        flash('danger', 'You do not have permission to impersonate affiliates.');
        redirect('/manager/affiliates');
    }
    $targetId = (int)$_GET['id'];
    if ($user['role'] === 'admin') {
        $ts = db()->prepare("SELECT * FROM users WHERE id=? AND role='affiliate' LIMIT 1");
        $ts->execute([$targetId]);
    } else {
        $ts = db()->prepare("SELECT * FROM users WHERE id=? AND manager_id=? AND role='affiliate' LIMIT 1");
        $ts->execute([$targetId, $user['id']]);
    }
    $target = $ts->fetch();
    if ($target) {
        $mgrId = (int)$user['id'];
        try { managerAuditLog($user, 'affiliate.impersonate', 'user', $targetId, null, ['affiliate' => $target['username']], 'Manager impersonated assigned affiliate'); } catch (Throwable $e) {}
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['user_id'] = $targetId;
        $_SESSION['impersonated_by'] = $mgrId;
        $_SESSION['impersonate_return'] = '/manager/affiliates';
        try { logLogin($targetId, 'success', $mgrId); } catch (Throwable $e) {}
        session_write_close();
        redirect('/affiliate');
    }
    flash('danger', 'Affiliate not found or not assigned to you.');
    redirect('/manager/affiliates');
}

// ── INCLUDE PANEL ──
$panelMap = [
    'admin'      => __DIR__ . '/admin/index.php',
    'affiliate'  => __DIR__ . '/affiliate/index.php',
    'advertiser' => __DIR__ . '/advertiser/index.php',
    'manager'    => __DIR__ . '/manager/index.php',
];

if (isset($panelMap[$section]) && file_exists($panelMap[$section])) {
    require $panelMap[$section];
    exit;
}

// ── LANDING PAGE (unauthenticated home) ──
if ($section === '' && !isset($_GET['login']) && !isset($_POST['login'])) {
    require __DIR__ . '/landing.php';
    exit;
}

// ── LOGIN / REGISTER PAGE ──
$showRegister = $section === 'register';
$flash = getFlash();
$refCode = $_GET['ref'] ?? '';

// Detect if user is registering as an advertiser (changes the form fields shown)
$regRole = $_GET['role'] ?? $_POST['role'] ?? 'affiliate';
if (!in_array($regRole, ['affiliate', 'advertiser'])) $regRole = 'affiliate';
$isAdvertiser = $regRole === 'advertiser';

$loginLogo = setting('login_logo_path', '');
$favicon = setting('favicon_path', '/assets/img/favicon.png?v=20261206');
$authSiteName = setting('site_name', 'MAILSZO');
$authBrand = strtoupper(preg_replace('/\.com$/i', '', $authSiteName));
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($authBrand) ?> – <?= $showRegister ? 'Register' : 'Sign In' ?></title>
<?php if ($favicon): ?><link rel="icon" href="<?= e($favicon) ?>"><?php else: ?><link rel="icon" type="image/png" href="/assets/img/favicon.png?v=20261206">
<link rel="apple-touch-icon" href="/assets/img/favicon.png?v=20261206"><?php endif; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/css/style.css?v=5.1">
<style>
:root{
  --primary:#2563eb;
  --purple-light:#2563eb;
  --text-muted:#64748b;
  --border:rgba(15,23,42,0.10);
}
*{box-sizing:border-box}
body.auth-body{
  margin:0;min-height:100dvh;
  font-family:'Inter','Plus Jakarta Sans',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;
  color:#0f172a;
  background:
    radial-gradient(ellipse 60% 50% at 10% 8%, rgba(191,219,254,0.55) 0%, transparent 65%),
    radial-gradient(ellipse 55% 48% at 92% 90%, rgba(199,210,254,0.50) 0%, transparent 65%),
    #f8faff;
  display:flex;align-items:center;justify-content:center;
  padding:28px 18px;
}
.auth-shell{
  width:100%;max-width:980px;
  background:#ffffff;
  border:1px solid rgba(15,23,42,0.08);
  border-radius:24px;
  box-shadow:0 30px 70px -20px rgba(11,19,43,0.18), 0 6px 20px -6px rgba(37,99,235,0.08);
  overflow:hidden;
  display:grid;grid-template-columns:1fr;
}
.auth-shell.is-register{max-width:680px}
.auth-brand-pane{
  display:none;
  background:linear-gradient(155deg,#0b132b 0%,#172554 52%,#2563eb 100%);
  color:#fff;padding:44px 40px;position:relative;overflow:hidden;
  flex-direction:column;justify-content:space-between;
}
.auth-brand-pane::before{
  content:'';position:absolute;top:-90px;right:-70px;width:280px;height:280px;border-radius:50%;
  background:radial-gradient(circle,rgba(99,102,241,0.42) 0%,transparent 70%);pointer-events:none;
}
.auth-brand-pane::after{
  content:'';position:absolute;bottom:-100px;left:-60px;width:260px;height:260px;border-radius:50%;
  background:radial-gradient(circle,rgba(56,189,248,0.28) 0%,transparent 70%);pointer-events:none;
}
.auth-pane-logo{display:inline-flex;align-items:center;gap:10px;text-decoration:none;color:#fff;position:relative;z-index:1}
.auth-pane-logo span{font-family:'Plus Jakarta Sans',sans-serif;font-size:21px;font-weight:800;letter-spacing:-0.02em}
.auth-pane-copy{position:relative;z-index:1;margin:36px 0}
.auth-pane-copy h2{font-family:'Plus Jakarta Sans',sans-serif;font-size:30px;font-weight:800;line-height:1.15;letter-spacing:-0.025em;margin:0 0 14px;color:#fff}
.auth-pane-copy p{font-size:14.5px;color:#cbd5e1;line-height:1.68;margin:0 0 26px}
.auth-perks{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:12px}
.auth-perks li{display:flex;align-items:center;gap:10px;font-size:13.5px;color:#e2e8f0;font-weight:500}
.auth-perk-dot{
  width:22px;height:22px;border-radius:50%;background:rgba(16,185,129,0.20);border:1px solid rgba(52,211,153,0.45);
  color:#34d399;display:inline-flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;flex-shrink:0;
}
.auth-pane-stats{
  position:relative;z-index:1;
  display:grid;grid-template-columns:repeat(2,1fr);gap:10px;
  background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.14);
  border-radius:14px;padding:14px 16px;backdrop-filter:blur(10px);
}
.auth-pane-stats strong{display:block;font-family:'Plus Jakarta Sans',sans-serif;font-size:18px;font-weight:800;color:#fff}
.auth-pane-stats span{font-size:11.5px;color:#bfdbfe}

.auth-form-pane{padding:36px 34px;background:#ffffff}
.auth-back{
  display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:600;
  color:#64748b;text-decoration:none;margin-bottom:22px;transition:color .2s;
}
.auth-back:hover{color:#2563eb}
.auth-head{margin-bottom:24px}
.auth-mobile-brand{display:inline-flex;align-items:center;gap:9px;margin-bottom:14px}
.auth-mobile-brand span{font-family:'Plus Jakarta Sans',sans-serif;font-size:20px;font-weight:800;color:#0b132b;letter-spacing:-0.02em}
.auth-head h1{
  font-family:'Plus Jakarta Sans',sans-serif;font-size:26px;font-weight:800;
  letter-spacing:-0.025em;color:#0b132b;margin:0 0 6px;background:none;-webkit-text-fill-color:#0b132b;
}
.auth-head p{font-size:14px;color:#64748b;margin:0}

.auth-form-pane .form-group{margin-bottom:16px}
.auth-form-pane label{display:block;font-size:13px;font-weight:600;color:#334155;margin-bottom:6px}
.auth-form-pane .form-control,
.auth-form-pane .form-select,
.auth-form-pane textarea.form-control{
  width:100%;padding:11px 14px;border-radius:11px;
  background:#f8fafc!important;color:#0f172a!important;
  border:1px solid #cbd5e1!important;font-size:14px;
  transition:border-color .2s, box-shadow .2s, background-color .2s;
  outline:none;
}
.auth-form-pane .form-control::placeholder{color:#94a3b8}
.auth-form-pane .form-control:focus,
.auth-form-pane .form-select:focus,
.auth-form-pane textarea.form-control:focus{
  background:#ffffff!important;border-color:#2563eb!important;
  box-shadow:0 0 0 4px rgba(37,99,235,0.12)!important;
}
.pw-wrap{position:relative}
.pw-wrap .form-control{padding-right:44px}
.pw-eye{
  position:absolute;right:10px;top:50%;transform:translateY(-50%);
  background:transparent;border:none;color:#64748b;cursor:pointer;
  padding:4px 6px;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;
}
.pw-eye:hover{color:#2563eb}
.auth-submit{
  width:100%;padding:13px 20px;border:none;border-radius:11px;cursor:pointer;
  background:linear-gradient(135deg,#2563eb 0%,#4f46e5 100%)!important;
  color:#fff!important;font-family:'Plus Jakarta Sans',sans-serif;font-size:15px;font-weight:700;
  box-shadow:0 10px 24px -6px rgba(37,99,235,0.52);
  transition:transform .2s cubic-bezier(.22,1,.36,1), box-shadow .2s ease;
}
.auth-submit:hover{transform:translateY(-2px);box-shadow:0 16px 30px -6px rgba(37,99,235,0.58)}
.auth-alt-links{
  text-align:center;margin-top:20px;font-size:13.5px;color:#64748b;
  display:flex;flex-direction:column;gap:8px;
}
.auth-alt-links a{color:#2563eb;font-weight:600;text-decoration:none}
.auth-alt-links a:hover{text-decoration:underline}
.auth-footer{
  text-align:center;margin-top:24px;padding-top:18px;
  border-top:1px solid rgba(15,23,42,0.08);
  font-size:12px;color:#94a3b8;
}
.auth-form-pane .alert{border-radius:11px;font-size:13.5px;margin-bottom:16px}
.auth-form-pane .alert-danger{background:#fef2f2;color:#b91c1c;border:1px solid #fecaca}
.auth-form-pane .alert-warning{background:#fffbeb;color:#b45309;border:1px solid #fde68a}
.auth-form-pane .alert-success{background:#ecfdf5;color:#047857;border:1px solid #a7f3d0}
.auth-form-pane .alert-info{background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe}
@media (min-width:860px){
  .auth-shell:not(.is-register){grid-template-columns:0.95fr 1.05fr}
  .auth-shell:not(.is-register) .auth-brand-pane{display:flex}
  .auth-shell:not(.is-register) .auth-mobile-brand{display:none}
  .auth-form-pane{padding:44px 42px}
}
@media (max-width:640px){
  body.auth-body{padding:16px 12px}
  .auth-form-pane{padding:26px 20px}
}
</style>
</head>
<body class="auth-body theme-light">
<div class="auth-shell <?= $showRegister ? 'is-register' : '' ?>">
  <?php if (!$showRegister): ?>
  <aside class="auth-brand-pane">
    <a href="/" class="auth-pane-logo">
      <?php if ($loginLogo && file_exists($_SERVER['DOCUMENT_ROOT'] . $loginLogo)): ?>
        <img src="<?= e($loginLogo) ?>" alt="<?= e($authBrand) ?>" style="max-height:38px;filter:brightness(0) invert(1)">
      <?php else: ?>
        <svg width="32" height="32" viewBox="0 0 36 36" fill="none" aria-hidden="true">
          <path d="M4 28V9.5C4 7.6 6.2 6.6 7.7 7.8L18 16.5L28.3 7.8C29.8 6.6 32 7.6 32 9.5V28H26.2V16.8L18 23.6L9.8 16.8V28H4Z" fill="#60a5fa"/>
        </svg>
        <span><?= e($authBrand) ?></span>
      <?php endif; ?>
    </a>

    <div class="auth-pane-copy">
      <h2>Your Traffic.<br>Your Growth.<br>Your Earnings.</h2>
      <p>Sign in to manage high-converting global offers, monitor real-time S2S conversions, and withdraw weekly payouts effortlessly.</p>
      <ul class="auth-perks">
        <li><span class="auth-perk-dot">&#10003;</span>500+ Direct High-Converting Offers</li>
        <li><span class="auth-perk-dot">&#10003;</span>Real-Time SubID &amp; S2S Attribution</li>
        <li><span class="auth-perk-dot">&#10003;</span>Fast Weekly Crypto &amp; Wire Payouts</li>
      </ul>
    </div>

    <div class="auth-pane-stats">
      <div><strong>10,000+</strong><span>Active Affiliates</span></div>
      <div><strong>150+</strong><span>Global GEOs</span></div>
    </div>
  </aside>
  <?php endif; ?>

  <div class="auth-form-pane">
    <a href="/" class="auth-back">&larr; Back to Home</a>

    <div class="auth-head">
      <div class="auth-mobile-brand">
        <?php if ($loginLogo && file_exists($_SERVER['DOCUMENT_ROOT'] . $loginLogo)): ?>
          <img src="<?= e($loginLogo) ?>" alt="<?= e($authBrand) ?>" style="max-height:42px">
        <?php else: ?>
          <svg width="28" height="28" viewBox="0 0 36 36" fill="none" aria-hidden="true">
            <path d="M4 28V9.5C4 7.6 6.2 6.6 7.7 7.8L18 16.5L28.3 7.8C29.8 6.6 32 7.6 32 9.5V28H26.2V16.8L18 23.6L9.8 16.8V28H4Z" fill="#2563eb"/>
          </svg>
          <span><?= e($authBrand) ?></span>
        <?php endif; ?>
      </div>
      <h1><?= $showRegister ? ($isAdvertiser ? 'Advertiser Application' : 'Create Your Account') : 'Welcome Back' ?></h1>
      <p><?= $showRegister ? ($isAdvertiser ? 'Launch performance campaigns across our global partner network.' : 'Join ' . e($authBrand) . ' free and start monetizing your traffic today.') : 'Sign in to your ' . e($authBrand) . ' partner console to continue.' ?></p>
    </div>

    <?php if (!empty($loginError) && $loginError === '__pending__'): ?>
    <div class="alert alert-warning" style="white-space:pre-wrap"><?= nl2br(e(setting('pending_account_message', "Your account is currently inactive. Please contact support for activation.\nTelegram: @mailszo"))) ?></div>
    <?php elseif (!empty($loginError) && $loginError === '__unverified__'): ?>
    <div class="alert alert-warning">Please verify your email address before signing in. Check your inbox for the verification link.</div>
    <?php elseif (!empty($loginError)): ?>
    <div class="alert alert-danger"><?= e($loginError) ?></div>
    <?php endif; ?>
    <?php if (!empty($regError)): ?>
    <div class="alert alert-danger"><?= e($regError) ?></div>
    <?php endif; ?>
    <?php if (!empty($regSuccess)): ?>
    <div class="alert alert-success"><?= e($regSuccess) ?></div>
    <?php endif; ?>
    <?php if (isset($_GET['login'])): ?>
    <div class="alert alert-warning">Please sign in to continue.</div>
    <?php endif; ?>

    <?php
    $turnstileEnabled = setting('turnstile_enabled', '0') === '1';
    $turnstileSiteKey = setting('turnstile_site_key', '');
    ?>
    <?php if ($turnstileEnabled && $turnstileSiteKey): ?>
    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    <?php endif; ?>

    <?php if (!$showRegister): ?>
    <form method="POST" action="/login" data-loading>
      <div class="form-group">
        <label for="loginEmail">Email or Username</label>
        <input id="loginEmail" type="text" name="email" class="form-control" placeholder="you@company.com or username" required autofocus value="<?= e($_POST['email'] ?? '') ?>">
      </div>
      <div class="form-group">
        <label for="loginPass" style="display:flex;justify-content:space-between;align-items:center">
          <span>Password</span>
          <a href="/forgot-password" style="font-size:12.5px;color:#2563eb;font-weight:600;text-decoration:none">Forgot password?</a>
        </label>
        <div class="pw-wrap">
          <input id="loginPass" type="password" name="password" class="form-control" placeholder="Enter your password" required>
          <button type="button" class="pw-eye" aria-label="Toggle password visibility" onclick="var i=document.getElementById('loginPass');i.type=i.type==='password'?'text':'password';">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
          </button>
        </div>
      </div>
      <input type="hidden" name="login" value="1">
      <?php if ($turnstileEnabled && $turnstileSiteKey): ?>
      <div class="cf-turnstile" data-sitekey="<?= e($turnstileSiteKey) ?>" style="margin:12px 0"></div>
      <?php endif; ?>
      <button type="submit" class="auth-submit" style="margin-top:8px">Sign In &rarr;</button>
    </form>
    <div class="auth-alt-links">
      <span>Don't have an account? <a href="/register<?= $refCode ? '?ref=' . e($refCode) : '' ?>">Join as Affiliate</a></span>
      <span>Looking to buy traffic? <a href="/register?role=advertiser">Become an Advertiser</a></span>
    </div>

    <?php else: ?>
    <style>
    .reg-section-title {
      font-size:11px;font-weight:800;letter-spacing:.8px;text-transform:uppercase;
      color:var(--primary,#7c3aed);margin:20px 0 14px;padding-bottom:6px;
      border-bottom:2px solid color-mix(in srgb, var(--primary,#7c3aed) 20%, transparent);
    }
    .reg-section-title:first-child { margin-top:0; }
    .contact-badge {
      display:inline-flex;align-items:center;gap:5px;padding:3px 8px 3px 6px;
      border-radius:5px;font-size:11px;font-weight:700;color:#fff;margin-bottom:6px;
    }
    .contact-row { display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px; }
    .traffic-checks { display:flex;flex-direction:column;gap:8px;margin-top:6px; }
    .traffic-check-item { display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer; }
    .traffic-check-item input[type=checkbox] { width:15px;height:15px;flex-shrink:0;accent-color:var(--primary,#7c3aed); }
    @media(max-width:640px){
      .login-page { padding: 16px 12px !important; min-height: 100dvh !important; }
      .login-card { padding: 22px 16px !important; max-width: 100% !important; width: 100% !important; border-radius: 14px !important; }
      .form-row, .contact-row { grid-template-columns: 1fr !important; gap: 10px !important; }
      .form-control, .form-select, textarea.form-control { font-size: 16px !important; }
    }
    @media(max-width:480px){ .contact-row { grid-template-columns:1fr; } }
    </style>

    <?php if ($isAdvertiser): ?>
    <div style="margin-bottom:18px;padding:18px 20px;border-radius:10px;background:linear-gradient(135deg, #0d7c8b 0%, #14a8b8 100%);color:#fff">
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:6px">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>
        <h3 style="font-size:18px;font-weight:800;margin:0">Advertiser Registration</h3>
      </div>
      <p style="font-size:13px;opacity:.92;margin:0">Start running offers on our network. Post your CPA campaigns today.</p>
    </div>
    <?php endif; ?>

    <form method="POST" action="/register<?= $isAdvertiser ? '?role=advertiser' : '' ?>" data-loading id="regForm">
      <?php if ($refCode): ?>
      <div class="alert alert-info" style="margin-bottom:16px;font-size:13px">🎉 You were referred by a friend!</div>
      <input type="hidden" name="ref" value="<?= e($refCode) ?>">
      <?php endif; ?>

      <!-- ── PERSONAL / COMPANY INFORMATION ───────────────────── -->
      <div class="reg-section-title"><?= $isAdvertiser ? 'Company Information' : 'Personal Information' ?></div>
      <div class="form-row">
        <div class="form-group">
          <label>First Name <span style="color:var(--danger,#ef4444)">*</span></label>
          <input type="text" name="first_name" class="form-control" required value="<?= e($_POST['first_name'] ?? '') ?>">
        </div>
        <div class="form-group">
          <label>Last Name <span style="color:var(--danger,#ef4444)">*</span></label>
          <input type="text" name="last_name" class="form-control" required value="<?= e($_POST['last_name'] ?? '') ?>">
        </div>
      </div>
      <?php if ($isAdvertiser): ?>
      <input type="hidden" name="role" value="advertiser">
      <div class="form-group">
        <label>Company Name <span style="color:var(--danger,#ef4444)">*</span></label>
        <input type="text" name="company" class="form-control" placeholder="Your company or brand name" required value="<?= e($_POST['company'] ?? '') ?>">
      </div>
      <div class="form-group">
        <label>Username <span style="color:var(--danger,#ef4444)">*</span></label>
        <input type="text" name="username" class="form-control" placeholder="letters, numbers, underscore" required value="<?= e($_POST['username'] ?? '') ?>">
      </div>
      <?php else: ?>
      <div class="form-group">
          <label>Username <span style="color:var(--danger,#ef4444)">*</span></label>
          <input type="text" name="username" class="form-control" placeholder="letters, numbers, underscore" required value="<?= e($_POST['username'] ?? '') ?>">
          <input type="hidden" name="role" value="affiliate">
      </div>
      <?php endif; ?>
      <div class="form-group">
        <label><?= $isAdvertiser ? 'Business Email' : 'Email Address' ?> <span style="color:var(--danger,#ef4444)">*</span></label>
        <input type="email" name="email" class="form-control" placeholder="<?= $isAdvertiser ? 'business@yourcompany.com' : 'you@example.com' ?>" required value="<?= e($_POST['email'] ?? '') ?>">
      </div>
      <div class="form-row">
        <?php if (!$isAdvertiser): ?>
        <div class="form-group">
          <label>Company / Website</label>
          <input type="text" name="company" class="form-control" placeholder="Company or website name" value="<?= e($_POST['company'] ?? '') ?>">
        </div>
        <?php endif; ?>
        <div class="form-group">
          <label>Phone Number <span style="color:var(--danger,#ef4444)">*</span></label>
          <input type="tel" name="phone" class="form-control" placeholder="+1 555 000 0000" required value="<?= e($_POST['phone'] ?? '') ?>">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Country <span style="color:var(--danger,#ef4444)">*</span></label>
          <select name="country" class="form-select" required>
            <option value="">— Select Country —</option>
            <?php
            $countries = ['AF'=>'Afghanistan','AL'=>'Albania','DZ'=>'Algeria','AR'=>'Argentina','AM'=>'Armenia','AU'=>'Australia','AT'=>'Austria','AZ'=>'Azerbaijan','BH'=>'Bahrain','BD'=>'Bangladesh','BY'=>'Belarus','BE'=>'Belgium','BZ'=>'Belize','BO'=>'Bolivia','BR'=>'Brazil','BG'=>'Bulgaria','CA'=>'Canada','CL'=>'Chile','CN'=>'China','CO'=>'Colombia','HR'=>'Croatia','CZ'=>'Czech Republic','DK'=>'Denmark','EG'=>'Egypt','EE'=>'Estonia','FI'=>'Finland','FR'=>'France','GE'=>'Georgia','DE'=>'Germany','GH'=>'Ghana','GR'=>'Greece','HK'=>'Hong Kong','HU'=>'Hungary','IN'=>'India','ID'=>'Indonesia','IE'=>'Ireland','IL'=>'Israel','IT'=>'Italy','JP'=>'Japan','JO'=>'Jordan','KZ'=>'Kazakhstan','KE'=>'Kenya','KR'=>'South Korea','KW'=>'Kuwait','LV'=>'Latvia','LB'=>'Lebanon','LT'=>'Lithuania','MY'=>'Malaysia','MX'=>'Mexico','MA'=>'Morocco','NL'=>'Netherlands','NZ'=>'New Zealand','NG'=>'Nigeria','NO'=>'Norway','PK'=>'Pakistan','PE'=>'Peru','PH'=>'Philippines','PL'=>'Poland','PT'=>'Portugal','QA'=>'Qatar','RO'=>'Romania','RU'=>'Russia','SA'=>'Saudi Arabia','RS'=>'Serbia','SG'=>'Singapore','ZA'=>'South Africa','ES'=>'Spain','SE'=>'Sweden','CH'=>'Switzerland','TW'=>'Taiwan','TH'=>'Thailand','TR'=>'Turkey','UA'=>'Ukraine','AE'=>'United Arab Emirates','GB'=>'United Kingdom','US'=>'United States','UZ'=>'Uzbekistan','VN'=>'Vietnam'];
            foreach ($countries as $code => $name):
            ?>
            <option value="<?= $code ?>" <?= ($_POST['country'] ?? '') === $code ? 'selected' : '' ?>><?= $name ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php if (!$isAdvertiser): ?>
        <div class="form-group">
          <label>Street Address <span style="color:var(--danger,#ef4444)">*</span></label>
          <input type="text" name="street_address" class="form-control" placeholder="123 Main St, City, State" required value="<?= e($_POST['street_address'] ?? '') ?>">
        </div>
        <?php endif; ?>
      </div>

      <!-- ── CONTACT DETAILS ─────────────────────────────────── -->
      <div class="reg-section-title">Contact Details <span style="font-size:10px;font-weight:600;color:var(--danger,#ef4444);text-transform:none;letter-spacing:0">(at least one required)</span></div>

      <div id="contactWarning" style="display:none;background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.35);border-radius:7px;padding:10px 13px;margin-bottom:12px;font-size:12px;color:#d97706">
        ⚠ Please provide at least one contact method so we can reach you.
      </div>

      <div class="contact-row">
        <div class="form-group">
          <span class="contact-badge" style="background:#229ED9">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="white"><path d="M12 0C5.373 0 0 5.373 0 12s5.373 12 12 12 12-5.373 12-12S18.627 0 12 0zm5.562 8.248l-1.97 9.284c-.145.658-.537.818-1.084.508l-3-2.21-1.447 1.394c-.16.16-.295.295-.605.295l.213-3.053 5.56-5.023c.242-.213-.054-.333-.373-.12l-6.871 4.326-2.962-.924c-.643-.204-.657-.643.136-.953l11.57-4.461c.537-.194 1.006.131.833.937z"/></svg>
            TG Telegram ID
          </span>
          <input type="text" name="telegram" id="inp_telegram" class="form-control" placeholder="@username" value="<?= e($_POST['telegram'] ?? '') ?>" oninput="checkContact()">
        </div>
        <div class="form-group">
          <span class="contact-badge" style="background:#00AFF0">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="white"><path d="M12 0C5.374 0 0 5.373 0 12c0 6.628 5.374 12 12 12 6.629 0 12-5.372 12-12C24 5.373 18.629 0 12 0zm4.126 7.275c.23-.02.47.01.69.09.68.23 1.02.97.78 1.65l-2.57 7.48c-.19.54-.7.89-1.27.86-.38-.02-.73-.2-.96-.49l-1.86-2.41-1.02 1.01c-.35.35-.91.36-1.27.02-.35-.34-.37-.9-.03-1.26l1.14-1.13-2.59-2.04c-.5-.39-.58-1.11-.19-1.61.22-.28.55-.44.9-.44.18 0 .37.04.54.13l8.08 3.98z"/></svg>
            SK Skype ID
          </span>
          <input type="text" name="skype" id="inp_skype" class="form-control" placeholder="live:username" value="<?= e($_POST['skype'] ?? '') ?>" oninput="checkContact()">
        </div>
        <div class="form-group">
          <span class="contact-badge" style="background:#5865F2">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="white"><path d="M20.317 4.37a19.791 19.791 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.736 19.736 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057c.002.022.015.043.03.056a19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028c.462-.63.874-1.295 1.226-1.994a.076.076 0 0 0-.041-.106 13.107 13.107 0 0 1-1.872-.892.077.077 0 0 1-.008-.128 10.2 10.2 0 0 0 .372-.292.074.074 0 0 1 .077-.01c3.928 1.793 8.18 1.793 12.062 0a.074.074 0 0 1 .078.01c.12.098.246.198.373.292a.077.077 0 0 1-.006.127 12.299 12.299 0 0 1-1.873.892.077.077 0 0 0-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.839 19.839 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.03z"/></svg>
            DC Discord ID
          </span>
          <input type="text" name="discord" id="inp_discord" class="form-control" placeholder="username" value="<?= e($_POST['discord'] ?? '') ?>" oninput="checkContact()">
        </div>
      </div>

      <!-- ── ACCOUNT SECURITY ────────────────────────────────── -->
      <div class="reg-section-title">Account Security</div>
      <div class="form-row">
        <div class="form-group">
          <label>Password <span style="color:var(--danger,#ef4444)">*</span></label>
          <input type="password" name="password" id="regPassword" class="form-control" placeholder="Min. 8 characters" required oninput="checkPasswords()">
        </div>
        <div class="form-group">
          <label>Confirm Password <span style="color:var(--danger,#ef4444)">*</span></label>
          <input type="password" name="confirm_password" id="regConfirm" class="form-control" placeholder="Re-enter password" required oninput="checkPasswords()">
          <div id="pwMatchMsg" style="font-size:11px;margin-top:4px;display:none"></div>
        </div>
      </div>

      <!-- ── ADDITIONAL INFORMATION ──────────────────────────── -->
      <div class="reg-section-title">Additional Information</div>

      <?php if ($isAdvertiser): ?>
      <!-- Advertiser-specific fields -->
      <div class="form-group">
        <label>What is your primary industry / vertical? <span style="color:var(--danger,#ef4444)">*</span></label>
        <select name="primary_industry" class="form-select" required>
          <option value="">Select…</option>
          <?php
          $industries = ['E-commerce','Finance / Trading','Crypto','iGaming / Casino','Sports Betting','Dating','Adult','Nutra / Health','Sweepstakes','Mobile Apps','Software / SaaS','Lead Generation','Insurance','Education','Travel','Real Estate','Other'];
          foreach ($industries as $ind):
          ?>
          <option value="<?= e($ind) ?>" <?= ($_POST['primary_industry'] ?? '') === $ind ? 'selected' : '' ?>><?= e($ind) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group">
        <label>What is your monthly advertising budget? <span style="color:var(--danger,#ef4444)">*</span></label>
        <select name="monthly_budget" class="form-select" required>
          <option value="">Select…</option>
          <?php
          $budgets = ['<$1,000', '$1,000 – $5,000', '$5,000 – $25,000', '$25,000 – $100,000', '$100,000 – $500,000', '$500,000+'];
          foreach ($budgets as $b):
          ?>
          <option value="<?= e($b) ?>" <?= ($_POST['monthly_budget'] ?? '') === $b ? 'selected' : '' ?>><?= e($b) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group">
        <label>Company website (optional)</label>
        <input type="url" name="portfolio_url" class="form-control" placeholder="https://yourcompany.com" value="<?= e($_POST['portfolio_url'] ?? '') ?>">
      </div>

      <div class="form-group">
        <label>How did you hear about us? <span style="color:var(--danger,#ef4444)">*</span></label>
        <input type="text" name="heard_about" class="form-control" required placeholder="e.g. Google, conference, referral…" value="<?= e($_POST['heard_about'] ?? '') ?>">
      </div>

      <?php else: ?>
      <!-- Affiliate-specific fields -->
      <div class="form-group">
        <label>What are your main GEOs (countries) you target? <span style="color:var(--danger,#ef4444)">*</span></label>
        <input type="text" name="target_geos" class="form-control" placeholder="e.g. US, GB, CA, AU, DE" required value="<?= e($_POST['target_geos'] ?? '') ?>">
      </div>

      <div class="form-group">
        <label style="margin-bottom:6px;display:block">What traffic sources do you use? <span style="color:var(--danger,#ef4444)">*</span></label>
        <div class="traffic-checks">
          <?php
          $tSources = ['SEO','Social Media','Email Marketing','PPC','Native Ads','Push Notifications','Other'];
          $postedSources = (array)($_POST['traffic_sources'] ?? []);
          foreach ($tSources as $src):
          ?>
          <label class="traffic-check-item">
            <input type="checkbox" name="traffic_sources[]" value="<?= e($src) ?>" <?= in_array($src, $postedSources) ? 'checked' : '' ?>>
            <span><?= e($src) ?></span>
          </label>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="form-group">
        <label>What is your approximate monthly traffic volume? <span style="color:var(--danger,#ef4444)">*</span></label>
        <select name="traffic_volume" class="form-select" required>
          <option value="">Select…</option>
          <option value="<10K" <?= ($_POST['traffic_volume'] ?? '') === '<10K' ? 'selected' : '' ?>>Less than 10,000</option>
          <option value="10K-50K" <?= ($_POST['traffic_volume'] ?? '') === '10K-50K' ? 'selected' : '' ?>>10,000 – 50,000</option>
          <option value="50K-100K" <?= ($_POST['traffic_volume'] ?? '') === '50K-100K' ? 'selected' : '' ?>>50,000 – 100,000</option>
          <option value="100K-500K" <?= ($_POST['traffic_volume'] ?? '') === '100K-500K' ? 'selected' : '' ?>>100,000 – 500,000</option>
          <option value="500K-1M" <?= ($_POST['traffic_volume'] ?? '') === '500K-1M' ? 'selected' : '' ?>>500,000 – 1,000,000</option>
          <option value=">1M" <?= ($_POST['traffic_volume'] ?? '') === '>1M' ? 'selected' : '' ?>>More than 1,000,000</option>
        </select>
      </div>

      <div class="form-group">
        <label>Please provide your main website or portfolio URL</label>
        <input type="url" name="portfolio_url" class="form-control" placeholder="https://yourwebsite.com" value="<?= e($_POST['portfolio_url'] ?? '') ?>">
      </div>

      <div class="form-group">
        <label>Describe your marketing experience <span style="color:var(--danger,#ef4444)">*</span></label>
        <textarea name="marketing_experience" class="form-control" rows="3" required placeholder="Tell us about your experience in affiliate marketing…"><?= e($_POST['marketing_experience'] ?? '') ?></textarea>
      </div>

      <div class="form-group">
        <label>How did you hear about us? <span style="color:var(--danger,#ef4444)">*</span></label>
        <input type="text" name="heard_about" class="form-control" required placeholder="e.g. Google, Friend referral, Telegram group…" value="<?= e($_POST['heard_about'] ?? '') ?>">
      </div>
      <?php endif; ?>

      <?php if (!empty($regQuestions)): ?>
      <div style="margin:4px 0 8px;padding:12px 0;border-top:1px solid var(--border)">
        <?php foreach ($regQuestions as $q): ?>
        <div class="form-group">
          <label><?= e($q['question']) ?><?= $q['required'] ? ' <span style="color:var(--danger,#ef4444)">*</span>' : '' ?></label>
          <?php if ($q['field_type'] === 'textarea'): ?>
            <textarea name="rq_<?= $q['id'] ?>" class="form-control" rows="3" <?= $q['required'] ? 'required' : '' ?>><?= e($_POST['rq_' . $q['id']] ?? '') ?></textarea>
          <?php elseif ($q['field_type'] === 'select' && $q['options']): ?>
            <?php $opts = json_decode($q['options'], true) ?: []; ?>
            <select name="rq_<?= $q['id'] ?>" class="form-select" <?= $q['required'] ? 'required' : '' ?>>
              <option value="">— Select —</option>
              <?php foreach ($opts as $opt): ?>
              <option value="<?= e($opt) ?>" <?= (($_POST['rq_' . $q['id']] ?? '') === $opt) ? 'selected' : '' ?>><?= e($opt) ?></option>
              <?php endforeach; ?>
            </select>
          <?php elseif ($q['field_type'] === 'checkbox'): ?>
            <label class="form-check">
              <input type="checkbox" name="rq_<?= $q['id'] ?>" value="yes" <?= !empty($_POST['rq_' . $q['id']]) ? 'checked' : '' ?> <?= $q['required'] ? 'required' : '' ?>>
              <div class="form-check-indicator"></div>
              <span class="form-check-label">Yes</span>
            </label>
          <?php else: ?>
            <input type="text" name="rq_<?= $q['id'] ?>" class="form-control" value="<?= e($_POST['rq_' . $q['id']] ?? '') ?>" <?= $q['required'] ? 'required' : '' ?>>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div style="margin:24px 0 12px;display:flex;flex-direction:column;gap:12px;">
      <?php if ($isAdvertiser): ?>
        <label class="form-check">
          <input type="checkbox" name="agree_tos" required>
          <div class="form-check-indicator"></div>
          <span class="form-check-label" style="font-size:13px">I agree to the <a href="/terms-of-service" target="_blank" style="color:var(--primary)">Terms of Service</a> <span style="color:var(--danger,#ef4444)">*</span></span>
        </label>
        <label class="form-check">
          <input type="checkbox" name="agree_fraud" required>
          <div class="form-check-indicator"></div>
          <span class="form-check-label" style="font-size:13px">I agree to the <a href="/anti-fraud-policy" target="_blank" style="color:var(--primary)">Anti-Fraud Policy</a> <span style="color:var(--danger,#ef4444)">*</span></span>
        </label>
        <label class="form-check">
          <input type="checkbox" name="agree_refund" required>
          <div class="form-check-indicator"></div>
          <span class="form-check-label" style="font-size:13px">I agree to the <a href="/refund-payment-policy" target="_blank" style="color:var(--primary)">Refund Policy</a> <span style="color:var(--danger,#ef4444)">*</span></span>
        </label>
      <?php else: ?>
        <label class="form-check">
          <input type="checkbox" name="agree_tos" required>
          <div class="form-check-indicator"></div>
          <span class="form-check-label" style="font-size:13px">I agree to the <a href="/terms-of-service" target="_blank" style="color:var(--primary)">Terms of Service</a> <span style="color:var(--danger,#ef4444)">*</span></span>
        </label>
        <label class="form-check">
          <input type="checkbox" name="agree_affiliate" required>
          <div class="form-check-indicator"></div>
          <span class="form-check-label" style="font-size:13px">I agree to the <a href="/affiliate-agreement" target="_blank" style="color:var(--primary)">Affiliate Agreement</a> <span style="color:var(--danger,#ef4444)">*</span></span>
        </label>
        <label class="form-check">
          <input type="checkbox" name="agree_fraud" required>
          <div class="form-check-indicator"></div>
          <span class="form-check-label" style="font-size:13px">I agree to the <a href="/anti-fraud-policy" target="_blank" style="color:var(--primary)">Anti-Fraud Policy</a> <span style="color:var(--danger,#ef4444)">*</span></span>
        </label>
        <label class="form-check">
          <input type="checkbox" name="agree_refund" required>
          <div class="form-check-indicator"></div>
          <span class="form-check-label" style="font-size:13px">I agree to the <a href="/refund-payment-policy" target="_blank" style="color:var(--primary)">Refund Policy</a> <span style="color:var(--danger,#ef4444)">*</span></span>
        </label>
      <?php endif; ?>
      </div>


      <?php if ($turnstileEnabled && $turnstileSiteKey): ?>
      <div class="cf-turnstile" data-sitekey="<?= e($turnstileSiteKey) ?>" style="margin:12px 0"></div>
      <?php endif; ?>

      <button type="submit" class="btn btn-primary btn-block btn-lg" style="margin-top:12px"><?= $isAdvertiser ? 'Submit Application' : 'Create Account' ?></button>
    </form>

    <p style="text-align:center;margin-top:16px;font-size:13px;color:var(--text-muted)">
      Already have an account? <a href="/" style="color:var(--purple-light)">Sign in</a>
    </p>

    <script>
    function checkContact() {
      const tg = document.getElementById('inp_telegram').value.trim();
      const sk = document.getElementById('inp_skype').value.trim();
      const dc = document.getElementById('inp_discord').value.trim();
      document.getElementById('contactWarning').style.display = (tg || sk || dc) ? 'none' : 'block';
    }
    function checkPasswords() {
      const pw  = document.getElementById('regPassword').value;
      const cpw = document.getElementById('regConfirm').value;
      const msg = document.getElementById('pwMatchMsg');
      if (!cpw) { msg.style.display = 'none'; return; }
      if (pw === cpw) {
        msg.style.display = 'block';
        msg.style.color = 'var(--green,#22c55e)';
        msg.textContent = '✓ Passwords match';
      } else {
        msg.style.display = 'block';
        msg.style.color = 'var(--danger,#ef4444)';
        msg.textContent = '✗ Passwords do not match';
      }
    }
    document.getElementById('regForm').addEventListener('submit', function(e) {
      const tg = document.getElementById('inp_telegram').value.trim();
      const sk = document.getElementById('inp_skype').value.trim();
      const dc = document.getElementById('inp_discord').value.trim();
      if (!tg && !sk && !dc) {
        e.preventDefault();
        document.getElementById('contactWarning').style.display = 'block';
        document.getElementById('contactWarning').scrollIntoView({behavior:'smooth', block:'center'});
        return;
      }
      const pw  = document.getElementById('regPassword').value;
      const cpw = document.getElementById('regConfirm').value;
      if (pw !== cpw) {
        e.preventDefault();
        document.getElementById('pwMatchMsg').style.display = 'block';
        document.getElementById('pwMatchMsg').style.color = 'var(--danger,#ef4444)';
        document.getElementById('pwMatchMsg').textContent = '✗ Passwords do not match';
        document.getElementById('regConfirm').scrollIntoView({behavior:'smooth', block:'center'});
      }
    });
    // Show contact warning on page load if all empty (after a failed submission)
    checkContact();
    </script>
    <?php endif; ?>

    <div class="auth-footer">
      &copy; <?= date('Y') ?> <?= e($authBrand) ?>. All Rights Reserved. | <?= e(strtolower($authSiteName)) ?> Performance Affiliate Network
    </div>
  </div>
</div>
<script src="/assets/js/app.js"></script>
</body>
</html>
