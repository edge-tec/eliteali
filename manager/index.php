<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/functions.php';
startSecureSession();
sendSecurityHeaders();
require_once __DIR__ . '/../core/layout.php';
require_once __DIR__ . '/../core/mailer.php';

$user = requireRole('manager', 'admin');

// Ensure manager tables & columns exist (prevents blank 500 on fresh installs)
try {
    $_mdb = db();
    try { $_mdb->query("SELECT 1 FROM manager_commissions LIMIT 1"); }
    catch (Throwable $e) {
        $_mdb->exec("CREATE TABLE IF NOT EXISTS `manager_commissions` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `manager_id` INT NOT NULL,
          `affiliate_id` INT NOT NULL,
          `conversion_id` INT NOT NULL,
          `advertiser_revenue` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `affiliate_payout` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `net_profit` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `commission_rate` DECIMAL(5,2) NOT NULL DEFAULT 10.00,
          `commission_amount` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `status` ENUM('pending','paid') NOT NULL DEFAULT 'pending',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `manager_id` (`manager_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    try { $_mdb->query("SELECT 1 FROM manager_payment_requests LIMIT 1"); }
    catch (Throwable $e) {
        $_mdb->exec("CREATE TABLE IF NOT EXISTS `manager_payment_requests` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `manager_id` INT NOT NULL,
          `amount` DECIMAL(15,4) NOT NULL,
          `method` VARCHAR(50) DEFAULT NULL,
          `details` TEXT DEFAULT NULL,
          `status` ENUM('pending','processing','paid','rejected') NOT NULL DEFAULT 'pending',
          `notes` TEXT DEFAULT NULL,
          `pdf_path` VARCHAR(255) DEFAULT NULL,
          `processed_by` INT DEFAULT NULL,
          `processed_at` DATETIME DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `manager_id` (`manager_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
} catch (Throwable $e) {}

$uri = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$segments = explode('/', $uri);
$page = $segments[1] ?? '';

// Handle manager affiliate impersonation even if web server routes /manager/* directly here
if ($page === 'impersonate' && isset($_GET['id'])) {
    if ($user['role'] === 'admin' && file_exists(__DIR__ . '/../core/services/AdminRbacService.php')) {
        require_once __DIR__ . '/../core/services/AdminRbacService.php';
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

if (!empty($_SESSION['require_2fa_enrollment'])) {
    if (setting('enforce_2fa_manager', '0') !== '1') {
        unset($_SESSION['require_2fa_enrollment']);
    } elseif ($page !== 'security') {
        redirect('/manager/security');
    }
}

// Mark notifications read
if (isset($_GET['mark_read'])) {
    db()->prepare("UPDATE notifications SET is_read=1 WHERE user_id=?")->execute([$user['id']]);
    redirect('/manager/notifications');
}

ob_start();

switch ($page) {
    case 'dashboard':
    case '':
        include __DIR__ . '/pages/dashboard.php';
        break;
    case 'affiliates':
        include __DIR__ . '/pages/affiliates.php';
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
    case 'reports':
        include __DIR__ . '/pages/reports.php';
        break;
    case 'pivot-reports':
        include __DIR__ . '/pages/pivot_reports.php';
        break;
    case 'tracking-debugger':
        include __DIR__ . '/pages/tracking_debugger.php';
        break;
    case 'postbacks':
        include __DIR__ . '/pages/postbacks.php';
        break;
    case 'disputes':
        include __DIR__ . '/pages/disputes.php';
        break;
    case 'commissions':
        include __DIR__ . '/pages/commissions.php';
        break;
    case 'email-changes':
        include __DIR__ . '/pages/email_changes.php';
        break;
    case 'payments':
        include __DIR__ . '/pages/payments.php';
        break;
    case 'invoices':
        include __DIR__ . '/pages/invoices.php';
        break;
    case 'invoice':
        $invId = (int)($_GET['id'] ?? 0);
        $invS = db()->prepare("SELECT pr.*, u.username, u.email, u.first_name, u.last_name FROM manager_payment_requests pr LEFT JOIN users u ON u.id=pr.manager_id WHERE pr.id=? AND pr.manager_id=?");
        $invS->execute([$invId, $user['id']]);
        $invPayment = $invS->fetch();
        if (!$invPayment) { http_response_code(404); echo '<div class="empty-state"><h3>Invoice not found.</h3></div>'; break; }
        $recipient = ['username' => $invPayment['username'], 'email' => $invPayment['email'], 'first_name' => $invPayment['first_name'] ?? '', 'last_name' => $invPayment['last_name'] ?? ''];
        while (ob_get_level()) ob_end_clean();
        echo generateInvoiceHtml($invPayment, $recipient, 'manager');
        exit;
    case 'payment-receipt':
        $rcptId = (int)($_GET['id'] ?? 0);
        $rcptS = db()->prepare("SELECT pr.*, u.username, u.email, u.first_name, u.last_name FROM manager_payment_requests pr LEFT JOIN users u ON u.id=pr.manager_id WHERE pr.id=? AND pr.manager_id=?");
        $rcptS->execute([$rcptId, $user['id']]);
        $rcptPayment = $rcptS->fetch();
        if (!$rcptPayment) { http_response_code(404); echo '<div class="empty-state"><h3>Receipt not found.</h3></div>'; break; }
        $recipient = ['username' => $rcptPayment['username'], 'email' => $rcptPayment['email'], 'first_name' => $rcptPayment['first_name'] ?? '', 'last_name' => $rcptPayment['last_name'] ?? ''];
        while (ob_get_level()) ob_end_clean();
        echo generatePaymentReceiptHtml($rcptPayment, $recipient, 'manager');
        exit;
    case 'chat':
        include __DIR__ . '/pages/chat.php';
        break;
    case 'profile':
        include __DIR__ . '/pages/profile.php';
        break;
    case 'security':
        include __DIR__ . '/../core/views/two_fa_panel.php';
        break;
    case 'audit-logs':
        include __DIR__ . '/pages/audit_logs.php';
        break;
    case 'fraud':
        include __DIR__ . '/pages/fraud.php';
        break;
    case 'notifications':
        db()->prepare("UPDATE notifications SET is_read=1 WHERE user_id=?")->execute([$user['id']]);
        $notifs = db()->prepare("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 100"); $notifs->execute([$user['id']]); $notifs = $notifs->fetchAll();
        echo '<div class="page-header"><div class="page-header-left"><h1>Notifications</h1></div></div><div class="card">';
        foreach ($notifs as $n) echo '<div style="padding:14px 20px;border-bottom:1px solid var(--border)"><strong>' . e($n['title']) . '</strong><div style="color:var(--text-secondary);font-size:13px">' . e($n['message']) . '</div><div style="font-size:11px;color:var(--text-muted);margin-top:4px">' . timeAgo($n['created_at']) . '</div></div>';
        if (empty($notifs)) echo '<div class="empty-state" style="padding:32px"><p>No notifications.</p></div>';
        echo '</div>';
        break;
    default:
        echo '<div class="empty-state"><h3>Page not found</h3></div>';
}

$content = ob_get_clean();
$pageTitle = ucfirst(str_replace(['-','_'],' ', $page ?: 'Dashboard'));
renderLayout('manager', $pageTitle, $content, $user, managerNav($user));
