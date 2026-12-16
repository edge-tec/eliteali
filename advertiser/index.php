<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/functions.php';
startSecureSession();
sendSecurityHeaders();
require_once __DIR__ . '/../core/layout.php';
require_once __DIR__ . '/../core/mailer.php';

$user = requireRole('advertiser', 'admin');

$uri = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$segments = explode('/', $uri);
$page = $segments[1] ?? '';

if (!empty($_SESSION['require_2fa_enrollment']) && $page !== 'security') {
    redirect('/advertiser/security');
}

// Mark notifications read
if (isset($_GET['mark_read'])) {
    db()->prepare("UPDATE notifications SET is_read=1 WHERE user_id=?")->execute([$user['id']]);
    redirect('/advertiser/notifications');
}

ob_start();

switch ($page) {
    case 'dashboard':
    case '':
        include __DIR__ . '/pages/dashboard.php';
        break;
    case 'offers':
        include __DIR__ . '/pages/offers.php';
        break;
    case 'creatives':
        include __DIR__ . '/pages/creatives.php';
        break;
    case 'promo-codes':
        include __DIR__ . '/pages/promo_codes.php';
        break;
    case 'conversions':
        include __DIR__ . '/pages/conversions.php';
        break;
    case 'reports':
        include __DIR__ . '/pages/reports.php';
        break;
    case 'profile':
        include __DIR__ . '/pages/profile.php';
        break;
    case 'api':
        include __DIR__ . '/pages/api.php';
        break;
    case 'wallet':
        include __DIR__ . '/pages/wallet.php';
        break;
    case 'invoices':
        include __DIR__ . '/pages/invoices.php';
        break;
    case 'security':
        include __DIR__ . '/../core/views/two_fa_panel.php';
        break;
    case 'notifications':
        db()->prepare("UPDATE notifications SET is_read=1 WHERE user_id=?")->execute([$user['id']]);
        $notifs = db()->prepare("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 100");
        $notifs->execute([$user['id']]);
        $notifs = $notifs->fetchAll();
        echo '<div class="page-header"><div class="page-header-left"><h1>Notifications</h1></div></div><div class="card">';
        foreach ($notifs as $n) echo '<div style="padding:14px 20px;border-bottom:1px solid var(--border)"><strong>' . e($n['title']) . '</strong><div style="color:var(--text-secondary);font-size:13px">' . e($n['message']) . '</div><div style="font-size:11px;color:var(--text-muted);margin-top:4px">' . timeAgo($n['created_at']) . '</div></div>';
        if (empty($notifs)) echo '<div class="empty-state" style="padding:32px"><p>No notifications.</p></div>';
        echo '</div>';
        break;
    default:
        echo '<div class="empty-state"><h3>Page not found</h3></div>';
}

$content = ob_get_clean();
$pageTitle = ucfirst(str_replace('-', ' ', $page ?: 'Dashboard'));
renderLayout('advertiser', $pageTitle, $content, $user, advertiserNav($user));
