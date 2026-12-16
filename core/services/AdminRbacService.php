<?php
/**
 * AdminRbacService — Granular Multi-Role Admin Staff Permissions (RBAC).
 *
 * Fail-Safe Design:
 *  - Any Admin with `admin_role_id` IS NULL (legacy / primary Super Admin) or role containing `*`
 *    automatically retains unrestricted Super Admin access (zero lockout risk).
 *  - Staff sub-admins assigned a scoped role (Finance Officer, Fraud Analyst, Offer Manager,
 *    Support Agent, or custom role) only access permitted modules & routes.
 */
require_once __DIR__ . '/../migrations/v20261204_01_enterprise_pro_ultra.php';

class AdminRbacService
{
    private PDO $db;
    private array $rolePermCache = [];

    public const PERMISSION_CATALOG = [
        'dashboard'      => 'Dashboard & Overview',
        'reports'        => 'Analytics, Reports & Pivot Reports',
        'users'          => 'Affiliates, Advertisers, Managers & Login Logs',
        'offers'         => 'Offers, Campaigns, Smartlinks, Prelanders, Creatives & Feeds',
        'traffic'        => 'Conversions, Clicks & Auto-Hide Rules',
        'integrations'   => 'Postbacks, Delivery Queue, Ad Pixels, Webhooks, Debugger & Alerts',
        'fraud'          => 'Fraud Command Center, IP Intel, Blocked Traffic, CTIT, IP Bans/Allowlist',
        'payouts'        => 'Affiliate/Manager Payments, Crypto Payouts, Invoices & Methods',
        'billing'        => 'Advertiser Wallets & Advertiser Invoices',
        'kyc'            => 'Affiliate KYC & Tax Compliance Review',
        'reconciliation' => 'Bulk CSV Conversion Reconciliation',
        'communications' => 'News, Notifications & Support Chat',
        'audit_logs'     => 'Audit Trail Logs',
        'system'         => 'Domains, Themes, Reg Questions, SEO, Settings & Upgrades',
        'staff_roles'    => 'Admin Staff Accounts & RBAC Roles',
    ];

    public const PAGE_PERMISSION_MAP = [
        ''                    => 'dashboard',
        'dashboard'           => 'dashboard',
        'analytics'           => 'reports',
        'reports'             => 'reports',
        'pivot-reports'       => 'reports',
        'affiliates'          => 'users',
        'advertisers'         => 'users',
        'managers'            => 'users',
        'email-changes'       => 'users',
        'login-logs'          => 'users',
        'offers'              => 'offers',
        'campaigns'           => 'offers',
        'smartlinks'          => 'offers',
        'prelanders'          => 'offers',
        'promo-codes'         => 'offers',
        'creatives'           => 'offers',
        'offer-feeds'         => 'offers',
        'conversions'         => 'traffic',
        'clicks'              => 'traffic',
        'auto-hide'           => 'traffic',
        'postbacks'           => 'integrations',
        'delivery-queue'      => 'integrations',
        'ad-pixels'           => 'integrations',
        'webhooks'            => 'integrations',
        'tracking-debugger'   => 'integrations',
        'automation-alerts'   => 'integrations',
        'fraud'               => 'fraud',
        'blocked-traffic'     => 'fraud',
        'subid-blacklist'     => 'fraud',
        'ip-bans'             => 'fraud',
        'ip-whitelist'        => 'fraud',
        'payments'            => 'payouts',
        'crypto-payouts'      => 'payouts',
        'invoices'            => 'payouts',
        'invoice'             => 'payouts',
        'payment-pdf'         => 'payouts',
        'impersonate'         => 'users',
        'manager-payments'    => 'payouts',
        'payout-management'   => 'payouts',
        'payment-methods'     => 'payouts',
        'advertiser-wallets'  => 'billing',
        'advertiser-invoices' => 'billing',
        'kyc'                 => 'kyc',
        'reconciliation'      => 'reconciliation',
        'news'                => 'communications',
        'notifications'       => 'communications',
        'chat'                => 'communications',
        'audit-logs'          => 'audit_logs',
        'domains'             => 'system',
        'theme-manager'       => 'system',
        'reg-questions'       => 'system',
        'seo'                 => 'system',
        'settings'            => 'system',
        'upgrade'             => 'system',
        'staff-roles'         => 'staff_roles',
    ];

    public function __construct(?PDO $pdo = null)
    {
        $this->db = $pdo ?? db();
        try { run_migration_v20261204_01($this->db); } catch (Throwable $e) {}
    }

    public function getUserPermissions(array $user): array
    {
        $roleId = (int)($user['admin_role_id'] ?? 0);
        if ($roleId <= 0) {
            return ['*']; // Primary / unassigned super admin
        }
        if (isset($this->rolePermCache[$roleId])) return $this->rolePermCache[$roleId];
        try {
            $st = $this->db->prepare("SELECT permissions_json FROM admin_staff_roles WHERE id=? LIMIT 1");
            $st->execute([$roleId]);
            $json = $st->fetchColumn();
            $perms = $json ? (json_decode((string)$json, true) ?: ['dashboard']) : ['*'];
            return $this->rolePermCache[$roleId] = $perms;
        } catch (Throwable $e) {
            return ['*'];
        }
    }

    public function hasPermission(array $user, string $perm): bool
    {
        if (($user['role'] ?? '') !== 'admin') return false;
        $perms = $this->getUserPermissions($user);
        return in_array('*', $perms, true) || in_array($perm, $perms, true);
    }

    public function canAccessPage(array $user, string $page): bool
    {
        if (in_array($page, ['profile', 'security', 'notifications', 'impersonate-exit'], true)) {
            return true;
        }
        $reqPerm = self::PAGE_PERMISSION_MAP[$page] ?? 'system';
        return $this->hasPermission($user, $reqPerm);
    }

    public function listRoles(): array
    {
        return $this->db->query("SELECT * FROM admin_staff_roles ORDER BY is_system DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createRole(string $name, string $description, array $perms): array
    {
        $name = trim($name);
        if ($name === '') return ['ok' => false, 'error' => 'Role name is required.'];
        $key = strtolower(preg_replace('/[^a-z0-9]+/', '_', $name));
        $key = trim($key, '_') ?: ('custom_' . bin2hex(random_bytes(3)));
        $validPerms = array_values(array_intersect(array_keys(self::PERMISSION_CATALOG), $perms));
        if (!in_array('dashboard', $validPerms, true)) array_unshift($validPerms, 'dashboard');

        try {
            $st = $this->db->prepare("INSERT INTO admin_staff_roles (role_key, name, description, permissions_json, is_system) VALUES (?,?,?,?,0)");
            $st->execute([substr($key, 0, 48), substr($name, 0, 100), substr(trim($description), 0, 250), json_encode($validPerms)]);
            return ['ok' => true, 'id' => (int)$this->db->lastInsertId()];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Role key already exists or invalid.'];
        }
    }

    public function assignStaffRole(int $adminUserId, ?int $roleId): bool
    {
        $st = $this->db->prepare("UPDATE users SET admin_role_id=? WHERE id=? AND role='admin'");
        return $st->execute([$roleId ?: null, $adminUserId]);
    }
}
