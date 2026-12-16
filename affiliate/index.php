<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/functions.php';
startSecureSession();
sendSecurityHeaders();
require_once __DIR__ . '/../core/layout.php';
require_once __DIR__ . '/../core/tracker.php';
require_once __DIR__ . '/../core/fraud.php';
require_once __DIR__ . '/../core/mailer.php';

$user = requireRole('affiliate', 'admin');
if ($user['role'] === 'admin') {
    // Admin can preview affiliate panel
}

$uri = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$segments = explode('/', $uri);
$page = $segments[1] ?? '';
$action = $_GET['action'] ?? $_POST['action'] ?? '';

if (!empty($_SESSION['require_2fa_enrollment']) && $page !== 'security') {
    redirect('/affiliate/security');
}

// Mark notifications read
if (isset($_GET['mark_read'])) {
    db()->prepare("UPDATE notifications SET is_read=1 WHERE user_id=?")->execute([$user['id']]);
    redirect('/affiliate/notifications');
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
    case 'campaigns':
        include __DIR__ . '/pages/campaigns.php';
        break;
    case 'smartlinks':
        include __DIR__ . '/pages/smartlinks.php';
        break;
    case 'conversions':
        include __DIR__ . '/pages/conversions.php';
        break;
    case 'clicks':
        include __DIR__ . '/pages/clicks.php';
        break;
    case 'reports':
        include __DIR__ . '/pages/reports.php';
        break;
    case 'pivot-reports':
        include __DIR__ . '/pages/pivot_reports.php';
        break;
    case 'postbacks':
        include __DIR__ . '/pages/postbacks.php';
        break;
    case 'payments':
        include __DIR__ . '/pages/payments.php';
        break;
    case 'kyc':
        include __DIR__ . '/pages/kyc.php';
        break;
    case 'invoices':
        include __DIR__ . '/pages/invoices.php';
        break;
    case 'transactions':
        include __DIR__ . '/pages/transactions.php';
        break;
    case 'invoice':
        $invId = (int)($_GET['id'] ?? 0);
        $invS = db()->prepare("SELECT pr.*, u.username, u.email, u.first_name, u.last_name FROM payment_requests pr LEFT JOIN users u ON u.id=pr.affiliate_id WHERE pr.id=? AND pr.affiliate_id=?");
        $invS->execute([$invId, $user['id']]);
        $invPayment = $invS->fetch();
        if (!$invPayment) { http_response_code(404); echo '<div class="empty-state"><h3>Invoice not found.</h3></div>'; break; }
        $recipient = ['username' => $invPayment['username'], 'email' => $invPayment['email'], 'first_name' => $invPayment['first_name'] ?? '', 'last_name' => $invPayment['last_name'] ?? ''];
        while (ob_get_level()) ob_end_clean();
        echo generateInvoiceHtml($invPayment, $recipient, 'affiliate');
        exit;
    case 'payment-receipt':
        $rcptId = (int)($_GET['id'] ?? 0);
        $rcptS = db()->prepare("SELECT pr.*, u.username, u.email, u.first_name, u.last_name FROM payment_requests pr LEFT JOIN users u ON u.id=pr.affiliate_id WHERE pr.id=? AND pr.affiliate_id=?");
        $rcptS->execute([$rcptId, $user['id']]);
        $rcptPayment = $rcptS->fetch();
        if (!$rcptPayment) { http_response_code(404); echo '<div class="empty-state"><h3>Receipt not found.</h3></div>'; break; }
        $recipient = ['username' => $rcptPayment['username'], 'email' => $rcptPayment['email'], 'first_name' => $rcptPayment['first_name'] ?? '', 'last_name' => $rcptPayment['last_name'] ?? ''];
        while (ob_get_level()) ob_end_clean();
        echo generatePaymentReceiptHtml($rcptPayment, $recipient, 'affiliate');
        exit;
    case 'profile':
        include __DIR__ . '/pages/profile.php';
        break;
    case 'api':
        include __DIR__ . '/pages/api.php';
        break;
    case 'shortener':
        include __DIR__ . '/pages/shortener.php';
        break;
    case 'link-builder':
        include __DIR__ . '/pages/link_builder.php';
        break;
    case 'news':
        include __DIR__ . '/pages/news.php';
        break;
    case 'referrals':
        include __DIR__ . '/pages/referrals.php';
        break;
    case 'security':
        include __DIR__ . '/pages/two_fa.php';
        break;
    case 'my-manager':
        include __DIR__ . '/pages/manager.php';
        break;
    case 'promo-codes':
        include __DIR__ . '/pages/promo_codes.php';
        break;
    case 'creatives':
        include __DIR__ . '/pages/creatives.php';
        break;
    case 'ad-pixels':
        include __DIR__ . '/pages/ad_pixels.php';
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
renderLayout('affiliate', $pageTitle, $content, $user, affiliateNav($user));
