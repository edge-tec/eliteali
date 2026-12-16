<?php
/**
 * Unified Multi-Role Two-Factor Authentication Panel.
 * Shared across Admin (/admin/security), Affiliate (/affiliate/security),
 * Advertiser (/advertiser/security), and Manager (/manager/security).
 */
require_once __DIR__ . '/../migrations/v20261120_01_enterprise_2fa_audit.php';
require_once __DIR__ . '/../services/TwoFactorService.php';
try { run_migration_v20261120_01(); } catch (Exception $e) {}

$db = db();
$tfa = new TwoFactorService($db);
$uid = (int)$user['id'];
$role = (string)$user['role'];
$baseUrl = '/' . $role . '/security';
$isMandatory = $tfa->isRoleMandatory($role);

// Refresh user record to get latest 2FA state
$uStmt = $db->prepare("SELECT * FROM users WHERE id=? LIMIT 1");
$uStmt->execute([$uid]);
$freshUser = $uStmt->fetch() ?: $user;
$twoFaEnabled = (bool)($freshUser['two_fa_enabled'] ?? 0);

$msg = $err = '';
$newRecoveryCodes = [];
$setupMode = false;
$setupSecret = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['_action'] ?? '';

    if ($action === 'setup') {
        $setupSecret = TwoFactorService::generateSecret(32);
        $_SESSION['pending_2fa_secret'] = $setupSecret;
        $setupMode = true;

    } elseif ($action === 'confirm') {
        $pendingSecret = (string)($_SESSION['pending_2fa_secret'] ?? '');
        $code = preg_replace('/\D/', '', (string)($_POST['code'] ?? ''));
        if ($pendingSecret && $code) {
            $res = $tfa->enableForUser($uid, $role, $pendingSecret, $code);
            if ($res['ok']) {
                unset($_SESSION['pending_2fa_secret'], $_SESSION['require_2fa_enrollment']);
                $_SESSION['auth_verified_at'] = time();
                $twoFaEnabled = true;
                $newRecoveryCodes = $res['recovery_codes'];
                $msg = 'Two-Factor Authentication is now active. Save your backup recovery codes below — they will only be shown once.';
            } else {
                $err = $res['error'] ?? 'Invalid authenticator code.';
                $setupSecret = $pendingSecret;
                $setupMode = true;
            }
        } else {
            $err = 'Please enter the 6-digit code from your authenticator app.';
            $setupSecret = $pendingSecret;
            $setupMode = true;
        }

    } elseif ($action === 'regenerate_codes') {
        $code = trim((string)($_POST['code'] ?? ''));
        $secret = $tfa->getDecryptedSecret($freshUser);
        if (!$secret) {
            $err = '2FA is not configured.';
        } else {
            $v = $tfa->verifyTotpWithReplayGuard($uid, $secret, $code);
            if ($v['ok']) {
                $_SESSION['auth_verified_at'] = time();
                $newRecoveryCodes = $tfa->regenerateRecoveryCodes($uid, $role, true);
                $msg = 'New backup recovery codes generated. Previous codes are invalidated.';
            } else {
                $err = $v['error'] ?? 'Invalid code.';
            }
        }

    } elseif ($action === 'revoke_device') {
        $devId = (int)($_POST['device_id'] ?? 0);
        if ($devId && $tfa->revokeTrustedDevice($uid, $devId)) {
            $msg = 'Trusted device revoked.';
        }

    } elseif ($action === 'revoke_all_devices') {
        $count = $tfa->revokeAllTrustedDevices($uid);
        $msg = "Revoked {$count} trusted device(s).";

    } elseif ($action === 'disable') {
        $code = trim((string)($_POST['code'] ?? ''));
        $res = $tfa->disableForUser($uid, $role, $code, false);
        if ($res['ok']) {
            $twoFaEnabled = false;
            $msg = '2FA has been disabled on your account.';
        } else {
            $err = $res['error'] ?? 'Could not disable 2FA.';
        }
    }
}

if (!empty($_SESSION['pending_2fa_secret']) && !$setupSecret && !$twoFaEnabled) {
    $setupSecret = (string)$_SESSION['pending_2fa_secret'];
    $setupMode = true;
}

$siteName = setting('site_name', 'eliteali.com');
$qrUrl = $setupSecret ? totpQrUrl($setupSecret, $freshUser['email'], $siteName) : '';
$remainingCodes = $twoFaEnabled ? $tfa->countRemainingRecoveryCodes($uid) : 0;
$trustedDevices = $twoFaEnabled ? $tfa->listTrustedDevices($uid) : [];
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Two-Factor Authentication (<?= ucfirst(e($role)) ?>)</h1>
    <p>Protect your account with TOTP (Google Authenticator, Microsoft Authenticator, Authy) and backup recovery codes.</p>
  </div>
</div>

<?php if ($isMandatory && !$twoFaEnabled): ?>
<div class="alert alert-warning">
  <strong>Action Required:</strong> Two-Factor Authentication is mandatory for <?= ucfirst(e($role)) ?> accounts. Please complete enrollment now.
</div>
<?php endif; ?>

<?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>

<?php if (!empty($newRecoveryCodes)): ?>
<div class="card" style="margin-bottom:20px;border:1px solid var(--yellow)">
  <div class="card-header"><span class="card-title">Backup Recovery Codes (Save Now — Shown Once)</span></div>
  <div class="card-body">
    <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">Store these single-use recovery codes in a secure password manager. Each code can be used once if you lose access to your authenticator device.</p>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:8px;font-family:monospace;font-size:14px">
      <?php foreach ($newRecoveryCodes as $rc): ?>
        <div style="background:var(--bg-secondary);border:1px solid var(--border);border-radius:6px;padding:8px;text-align:center;font-weight:700"><?= e($rc) ?></div>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($twoFaEnabled && !$setupMode): ?>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:20px">
  <div class="card">
    <div class="card-body">
      <div style="display:flex;align-items:center;gap:12px;margin-bottom:16px">
        <span style="width:40px;height:40px;background:rgba(16,185,129,.15);border-radius:50%;display:flex;align-items:center;justify-content:center">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
        </span>
        <div>
          <div style="font-weight:700;color:var(--green)">2FA is Active (AES-256-GCM Encrypted)</div>
          <div style="font-size:12px;color:var(--text-muted)">Remaining backup recovery codes: <strong><?= $remainingCodes ?></strong></div>
        </div>
      </div>

      <hr style="border-color:var(--border);margin:16px 0">
      <h4 style="font-size:13px;font-weight:700;margin-bottom:8px">Regenerate Backup Recovery Codes</h4>
      <form method="POST" style="display:flex;gap:8px;align-items:center;margin-bottom:16px">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="_action" value="regenerate_codes">
        <input type="text" name="code" class="form-control" placeholder="6-digit OTP" maxlength="6" inputmode="numeric" style="max-width:160px" required>
        <button type="submit" class="btn btn-secondary btn-sm">Regenerate Codes</button>
      </form>

      <?php if (!$isMandatory): ?>
      <hr style="border-color:var(--border);margin:16px 0">
      <p style="font-size:13px;color:var(--text-muted);margin-bottom:10px">Disable 2FA by entering your current authenticator or recovery code:</p>
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="_action" value="disable">
        <div class="form-group">
          <input type="text" name="code" class="form-control" placeholder="000000 or XXXX-XXXX" maxlength="12" required>
        </div>
        <button type="submit" class="btn btn-danger btn-sm">Disable 2FA</button>
      </form>
      <?php else: ?>
      <div class="alert alert-info" style="font-size:12px;margin-top:12px">2FA is enforced for <?= ucfirst(e($role)) ?> accounts and cannot be disabled.</div>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
      <span class="card-title">Trusted Devices (<?= count($trustedDevices) ?>)</span>
      <?php if (!empty($trustedDevices)): ?>
      <form method="POST" style="margin:0">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="_action" value="revoke_all_devices">
        <button type="submit" class="btn btn-danger btn-xs">Revoke All</button>
      </form>
      <?php endif; ?>
    </div>
    <div class="card-body">
      <?php if (empty($trustedDevices)): ?>
        <p style="font-size:13px;color:var(--text-muted)">No trusted devices currently active.</p>
      <?php else: ?>
        <?php foreach ($trustedDevices as $dev): ?>
        <div style="display:flex;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid var(--border)">
          <div>
            <div style="font-size:13px;font-weight:600"><?= e($dev['device_label'] ?: 'Trusted Browser') ?></div>
            <div style="font-size:11px;color:var(--text-muted)">IP: <?= e($dev['ip']) ?> · Expires: <?= e($dev['expires_at']) ?></div>
          </div>
          <form method="POST" style="margin:0">
            <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
            <input type="hidden" name="_action" value="revoke_device">
            <input type="hidden" name="device_id" value="<?= (int)$dev['id'] ?>">
            <button type="submit" class="btn btn-secondary btn-xs">Revoke</button>
          </form>
        </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php elseif ($setupMode): ?>
<div class="card" style="max-width:540px">
  <div class="card-body">
    <h3 style="font-size:15px;font-weight:700;margin-bottom:4px">Step 1: Scan QR Code</h3>
    <p style="font-size:13px;color:var(--text-muted);margin-bottom:16px">Scan using Google Authenticator, Microsoft Authenticator, or Authy.</p>
    <div style="text-align:center;margin:16px 0">
      <img src="<?= e($qrUrl) ?>" alt="2FA QR Code" style="width:200px;height:200px;border-radius:8px;background:#fff;padding:8px">
    </div>
    <details style="margin:12px 0">
      <summary style="font-size:12px;color:var(--text-muted);cursor:pointer">Can't scan? Enter setup key manually</summary>
      <div style="background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-sm);padding:12px;margin-top:8px;font-family:monospace;font-size:13px;letter-spacing:2px;text-align:center;word-break:break-all"><?= e($setupSecret) ?></div>
    </details>
    <hr style="border-color:var(--border);margin:20px 0">
    <h3 style="font-size:15px;font-weight:700;margin-bottom:4px">Step 2: Verify 6-Digit Code</h3>
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="confirm">
      <div class="form-group">
        <label>Authenticator Code</label>
        <input type="text" name="code" class="form-control" placeholder="000000" maxlength="6" inputmode="numeric" style="font-size:22px;letter-spacing:8px;text-align:center" required autofocus>
      </div>
      <div style="display:flex;gap:12px">
        <button type="submit" class="btn btn-primary">Verify &amp; Enable 2FA</button>
        <a href="<?= e($baseUrl) ?>" class="btn btn-secondary">Cancel</a>
      </div>
    </form>
  </div>
</div>

<?php else: ?>
<div class="card" style="max-width:540px">
  <div class="card-body">
    <div style="display:flex;align-items:center;gap:12px;margin-bottom:16px">
      <span style="width:40px;height:40px;background:rgba(245,158,11,.1);border-radius:50%;display:flex;align-items:center;justify-content:center">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
      </span>
      <div>
        <div style="font-weight:700;color:var(--yellow)">2FA is Currently Disabled</div>
        <div style="font-size:12px;color:var(--text-muted)">Enable TOTP + recovery codes to secure your <?= e($role) ?> account.</div>
      </div>
    </div>
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="setup">
      <button type="submit" class="btn btn-primary">Set Up 2FA</button>
    </form>
  </div>
</div>
<?php endif; ?>
