<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/functions.php';
startSecureSession();
sendSecurityHeaders();
require_once __DIR__ . '/../core/layout.php';
require_once __DIR__ . '/../core/tracker.php';
require_once __DIR__ . '/../core/fraud.php';
require_once __DIR__ . '/../core/mailer.php';

$uri = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$segments = explode('/', $uri);
$page = $segments[1] ?? 'dashboard';
$action = $_GET['action'] ?? $_POST['action'] ?? '';
$id = (int)($_GET['id'] ?? 0);

// Handle impersonate-exit even if web server routes /admin/* directly to admin/index.php
if ($page === 'impersonate-exit') {
    $originalId = (int)($_SESSION['impersonated_by'] ?? 0);
    $dest = (string)($_SESSION['impersonate_return'] ?? '/admin/affiliates');
    if ($originalId > 0) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['user_id'] = $originalId;
        try {
            $origRole = db()->prepare("SELECT role FROM users WHERE id=? LIMIT 1");
            $origRole->execute([$originalId]);
            if ($origRole->fetchColumn() === 'manager') $dest = '/manager/affiliates';
        } catch (Exception $e) {}
        session_write_close();
        redirect($dest);
    }
    $_SESSION = [];
    session_destroy();
    redirect('/?login=1');
}

$user = requireRole('admin');
require_once __DIR__ . '/../core/services/AdminRbacService.php';
$adminRbac = new AdminRbacService();

// Handle admin impersonate even if routed directly to admin/index.php
if ($page === 'impersonate' && isset($_GET['id'])) {
    if (!$adminRbac->hasPermission($user, 'users')) {
        flash('danger', 'Access denied: your staff role cannot impersonate accounts.');
        redirect('/admin');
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

// Enforce mandatory 2FA enrollment before accessing any other admin page
if (!empty($_SESSION['require_2fa_enrollment'])) {
    if (setting('enforce_2fa_admin', '0') !== '1') {
        unset($_SESSION['require_2fa_enrollment']);
    } elseif ($page !== 'security') {
        redirect('/admin/security');
    }
}

// Mark notifications read
if (isset($_GET['mark_read'])) {
    db()->prepare("UPDATE notifications SET is_read=1 WHERE user_id=?")->execute([$user['id']]);
    redirect('/admin/notifications');
}

ob_start();

if (!$adminRbac->canAccessPage($user, $page)) {
    http_response_code(403);
    echo '<div class="empty-state" style="padding:56px 24px"><h3>403 — Access Restricted</h3><p style="color:var(--text-muted);max-width:460px;margin:8px auto 18px">Your assigned admin staff role does not have permission to access <strong>/' . e($page) . '</strong>. Contact a Super Admin to adjust your RBAC permissions.</p><a href="/admin" class="btn btn-primary btn-sm">Back to Dashboard</a></div>';
} else switch ($page) {
    case 'dashboard':
    case '':
        include __DIR__ . '/pages/dashboard.php';
        break;
    case 'affiliates':
        include __DIR__ . '/pages/affiliates.php';
        break;
    case 'advertisers':
        include __DIR__ . '/pages/advertisers.php';
        break;
    case 'managers':
        include __DIR__ . '/pages/managers.php';
        break;
    case 'offers':
        include __DIR__ . '/pages/offers.php';
        break;
    case 'campaigns':
        include __DIR__ . '/pages/campaigns.php';
        break;
    case 'conversions':
        include __DIR__ . '/pages/conversions.php';
        break;
    case 'clicks':
        include __DIR__ . '/pages/clicks.php';
        break;
    case 'smartlinks':
        include __DIR__ . '/pages/smartlinks.php';
        break;
    case 'postbacks':
        include __DIR__ . '/pages/postbacks.php';
        break;
    case 'webhooks':
        include __DIR__ . '/pages/webhooks.php';
        break;
    case 'fraud':
        include __DIR__ . '/pages/fraud.php';
        break;
    case 'ip-bans':
        include __DIR__ . '/pages/ip_bans.php';
        break;
    case 'domains':
        include __DIR__ . '/pages/domains.php';
        break;
    case 'invoices':
        include __DIR__ . '/pages/invoices.php';
        break;
    case 'payments':
        include __DIR__ . '/pages/payments.php';
        break;
    case 'payment-methods':
        include __DIR__ . '/pages/payment_methods.php';
        break;
    case 'manager-payments':
        include __DIR__ . '/pages/manager_payments.php';
        break;
    case 'analytics':
        include __DIR__ . '/pages/analytics.php';
        break;
    case 'reports':
        include __DIR__ . '/pages/reports.php';
        break;
    case 'settings':
        include __DIR__ . '/pages/settings.php';
        break;
    case 'seo':
        include __DIR__ . '/pages/seo.php';
        break;
    case 'notifications':
        include __DIR__ . '/pages/notifications.php';
        break;
    case 'news':
        include __DIR__ . '/pages/news.php';
        break;
    case 'login-logs':
        include __DIR__ . '/pages/login_logs.php';
        break;
    case 'email-changes':
        include __DIR__ . '/pages/email_changes.php';
        break;
    case 'chat':
        include __DIR__ . '/pages/chat.php';
        break;
    case 'payment-pdf':
        include __DIR__ . '/pages/payment_pdf.php';
        break;
    case 'invoice':
        $invId   = (int)($_GET['id'] ?? 0);
        $invType = ($_GET['type'] ?? 'affiliate') === 'manager' ? 'manager' : 'affiliate';
        if ($invType === 'manager') {
            $invS = db()->prepare("SELECT pr.*, u.username, u.email, u.first_name, u.last_name FROM manager_payment_requests pr LEFT JOIN users u ON u.id=pr.manager_id WHERE pr.id=?");
        } else {
            $invS = db()->prepare("SELECT pr.*, u.username, u.email, u.first_name, u.last_name FROM payment_requests pr LEFT JOIN users u ON u.id=pr.affiliate_id WHERE pr.id=?");
        }
        $invS->execute([$invId]);
        $invPayment = $invS->fetch();
        if (!$invPayment) { http_response_code(404); echo 'Invoice not found.'; exit; }
        $recipient = ['username' => $invPayment['username'], 'email' => $invPayment['email'], 'first_name' => $invPayment['first_name'] ?? '', 'last_name' => $invPayment['last_name'] ?? ''];
        echo generateInvoiceHtml($invPayment, $recipient, $invType);
        exit;
    case 'reg-questions':
        include __DIR__ . '/pages/reg_questions.php';
        break;
    case 'payout-management':
        include __DIR__ . '/pages/payout_management.php';
        break;
    case 'auto-hide':
        include __DIR__ . '/pages/auto_hide.php';
        break;
    case 'theme-manager':
        include __DIR__ . '/pages/theme_manager.php';
        break;
    case 'prelanders':
        include __DIR__ . '/pages/prelanders.php';
        break;
    case 'ip-whitelist':
        include __DIR__ . '/pages/ip_whitelist.php';
        break;
    case 'blocked-traffic':
        include __DIR__ . '/pages/blocked_traffic.php';
        break;
    case 'upgrade':
        include __DIR__ . '/pages/upgrade.php';
        break;
    case 'security':
        include __DIR__ . '/../core/views/two_fa_panel.php';
        break;
    case 'profile':
        include __DIR__ . '/pages/profile.php';
        break;
    case 'audit-logs':
        include __DIR__ . '/pages/audit_logs.php';
        break;
    case 'subid-blacklist':
        include __DIR__ . '/pages/subid_blacklist.php';
        break;
    case 'promo-codes':
        include __DIR__ . '/pages/promo_codes.php';
        break;
    case 'creatives':
        include __DIR__ . '/pages/creatives.php';
        break;
    case 'advertiser-wallets':
        include __DIR__ . '/pages/advertiser_wallets.php';
        break;
    case 'advertiser-invoices':
        include __DIR__ . '/pages/advertiser_invoices.php';
        break;
    case 'crypto-payouts':
        include __DIR__ . '/pages/crypto_payouts.php';
        break;
    case 'ad-pixels':
        include __DIR__ . '/pages/ad_pixels.php';
        break;
    case 'tracking-debugger':
        include __DIR__ . '/pages/tracking_debugger.php';
        break;
    case 'pivot-reports':
        include __DIR__ . '/pages/pivot_reports.php';
        break;
    case 'offer-feeds':
        include __DIR__ . '/pages/offer_feeds.php';
        break;
    case 'automation-alerts':
        include __DIR__ . '/pages/automation_alerts.php';
        break;
    case 'delivery-queue':
        include __DIR__ . '/pages/delivery_queue.php';
        break;
    case 'kyc':
        include __DIR__ . '/pages/kyc.php';
        break;
    case 'staff-roles':
        include __DIR__ . '/pages/staff_roles.php';
        break;
    case 'reconciliation':
        include __DIR__ . '/pages/reconciliation.php';
        break;
    default:
        echo '<div class="empty-state"><h3>Page not found</h3></div>';
}

$content = ob_get_clean();
$pageTitle = ucfirst(str_replace(['-', '_'], ' ', $page === '' ? 'Dashboard' : $page));
renderLayout('admin', $pageTitle, $content, $user, adminNav($user));
