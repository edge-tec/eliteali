<?php
$db  = db();
$mgr = null;

if (!empty($user['manager_id'])) {
    try {
        // Use SELECT * to avoid missing-column errors on older installs
        // Don't filter by role — some setups use admin accounts as managers
        $s = $db->prepare("SELECT * FROM users WHERE id=? LIMIT 1");
        $s->execute([$user['manager_id']]);
        $row = $s->fetch();
        // Accept any role that can act as a manager
        if ($row && in_array($row['role'], ['manager','admin'])) {
            $mgr = $row;
        } elseif ($row) {
            $mgr = $row; // show regardless of role
        }
    } catch (Exception $e) {
        // If query fails completely, try minimal columns
        try {
            $s = $db->prepare("SELECT id, username, first_name, last_name, email, phone, telegram, skype FROM users WHERE id=? LIMIT 1");
            $s->execute([$user['manager_id']]);
            $mgr = $s->fetch() ?: null;
        } catch (Exception $e2) {}
    }
}

$mgrName    = $mgr ? trim(($mgr['first_name'] ?? '') . ' ' . ($mgr['last_name'] ?? '')) : '';
$mgrDisplay = $mgrName ?: ($mgr['username'] ?? '');
$mgrInitial = $mgrDisplay ? mb_strtoupper(mb_substr($mgrDisplay, 0, 1)) : '?';
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Your Affiliate Manager</h1>
  </div>
</div>

<?php if (!$mgr): ?>
<div class="card" style="max-width:520px;margin:0 auto;text-align:center;padding:48px 32px">
  <div style="width:64px;height:64px;border-radius:50%;background:var(--bg-tertiary);display:flex;align-items:center;justify-content:center;margin:0 auto 16px">
    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="1.8"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
  </div>
  <h3 style="font-size:16px;font-weight:700;margin-bottom:8px">No Manager Assigned</h3>
  <p style="font-size:13px;color:var(--text-muted)">You don't have a dedicated affiliate manager yet. Please contact support and we'll assign one to you shortly.</p>
</div>

<?php else: ?>
<div style="max-width:540px;margin:0 auto">

  <!-- Profile Card -->
  <div style="background:linear-gradient(135deg,#1a1040 0%,#0f172a 60%,#1a1040 100%);border-radius:16px;padding:36px 28px;text-align:center;position:relative;overflow:hidden;margin-bottom:16px;box-shadow:0 8px 32px rgba(0,0,0,.35)">
    <!-- Decorative blobs -->
    <div style="position:absolute;top:-40px;left:-40px;width:160px;height:160px;border-radius:50%;background:rgba(124,58,237,.18);pointer-events:none"></div>
    <div style="position:absolute;bottom:-50px;right:-30px;width:200px;height:200px;border-radius:50%;background:rgba(6,182,212,.1);pointer-events:none"></div>

    <div style="font-size:10px;font-weight:800;letter-spacing:2px;color:rgba(255,255,255,.45);text-transform:uppercase;margin-bottom:20px">Your Dedicated Manager</div>

    <!-- Avatar -->
    <div style="position:relative;display:inline-block;margin-bottom:14px">
      <div style="width:72px;height:72px;border-radius:50%;background:linear-gradient(135deg,#7c3aed,#5b21b6);display:flex;align-items:center;justify-content:center;font-size:28px;font-weight:800;color:#fff;margin:0 auto;box-shadow:0 4px 16px rgba(124,58,237,.5)">
        <?= e($mgrInitial) ?>
      </div>
      <div style="position:absolute;bottom:3px;right:3px;width:14px;height:14px;border-radius:50%;background:#10b981;border:2px solid #0f172a"></div>
    </div>

    <div style="font-size:20px;font-weight:800;color:#fff;margin-bottom:4px"><?= e($mgrDisplay) ?></div>
    <div style="font-size:13px;color:rgba(255,255,255,.5)">Affiliate Manager</div>
  </div>

  <!-- Contact Items -->
  <div style="display:flex;flex-direction:column;gap:10px;margin-bottom:16px">

    <?php if (!empty($mgr['email'])): ?>
    <a href="mailto:<?= e($mgr['email']) ?>" style="text-decoration:none">
      <div style="display:flex;align-items:center;gap:14px;background:var(--bg-card);border:1px solid var(--border);border-radius:12px;padding:16px 18px;transition:border-color .15s,box-shadow .15s" onmouseover="this.style.borderColor='var(--primary)';this.style.boxShadow='0 0 0 3px rgba(124,58,237,.12)'" onmouseout="this.style.borderColor='var(--border)';this.style.boxShadow='none'">
        <div style="width:38px;height:38px;border-radius:10px;background:rgba(124,58,237,.12);display:flex;align-items:center;justify-content:center;flex-shrink:0">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="#7c3aed" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
        </div>
        <div style="flex:1">
          <div style="font-size:10px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.7px;margin-bottom:2px">Email</div>
          <div style="font-size:14px;font-weight:600;color:var(--text-primary)"><?= e($mgr['email']) ?></div>
        </div>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
      </div>
    </a>
    <?php endif; ?>

    <?php if (!empty($mgr['telegram'])): ?>
    <a href="https://t.me/<?= e(ltrim($mgr['telegram'],'@')) ?>" target="_blank" style="text-decoration:none">
      <div style="display:flex;align-items:center;gap:14px;background:var(--bg-card);border:1px solid var(--border);border-radius:12px;padding:16px 18px;transition:border-color .15s,box-shadow .15s" onmouseover="this.style.borderColor='#229ED9';this.style.boxShadow='0 0 0 3px rgba(34,158,217,.12)'" onmouseout="this.style.borderColor='var(--border)';this.style.boxShadow='none'">
        <div style="width:38px;height:38px;border-radius:10px;background:rgba(34,158,217,.12);display:flex;align-items:center;justify-content:center;flex-shrink:0">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="#229ED9"><path d="M12 0C5.373 0 0 5.373 0 12s5.373 12 12 12 12-5.373 12-12S18.627 0 12 0zm5.562 8.248l-1.97 9.284c-.145.658-.537.818-1.084.508l-3-2.21-1.447 1.394c-.16.16-.295.295-.605.295l.213-3.053 5.56-5.023c.242-.213-.054-.333-.373-.12l-6.871 4.326-2.962-.924c-.643-.204-.657-.643.136-.953l11.57-4.461c.537-.194 1.006.131.833.937z"/></svg>
        </div>
        <div style="flex:1">
          <div style="font-size:10px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.7px;margin-bottom:2px">Telegram</div>
          <div style="font-size:14px;font-weight:600;color:var(--text-primary)"><?= e($mgr['telegram']) ?></div>
        </div>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
      </div>
    </a>
    <?php endif; ?>

    <?php if (!empty($mgr['skype'])): ?>
    <a href="skype:<?= e($mgr['skype']) ?>?chat" style="text-decoration:none">
      <div style="display:flex;align-items:center;gap:14px;background:var(--bg-card);border:1px solid var(--border);border-radius:12px;padding:16px 18px;transition:border-color .15s,box-shadow .15s" onmouseover="this.style.borderColor='#00AFF0';this.style.boxShadow='0 0 0 3px rgba(0,175,240,.12)'" onmouseout="this.style.borderColor='var(--border)';this.style.boxShadow='none'">
        <div style="width:38px;height:38px;border-radius:10px;background:rgba(0,175,240,.12);display:flex;align-items:center;justify-content:center;flex-shrink:0">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="#00AFF0"><path d="M12 0C5.374 0 0 5.373 0 12c0 6.628 5.374 12 12 12 6.629 0 12-5.372 12-12C24 5.373 18.629 0 12 0zm4.126 7.275c.23-.02.47.01.69.09.68.23 1.02.97.78 1.65l-2.57 7.48c-.19.54-.7.89-1.27.86-.38-.02-.73-.2-.96-.49l-1.86-2.41-1.02 1.01c-.35.35-.91.36-1.27.02-.35-.34-.37-.9-.03-1.26l1.14-1.13-2.59-2.04c-.5-.39-.58-1.11-.19-1.61.22-.28.55-.44.9-.44.18 0 .37.04.54.13l8.08 3.98z"/></svg>
        </div>
        <div style="flex:1">
          <div style="font-size:10px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.7px;margin-bottom:2px">Skype</div>
          <div style="font-size:14px;font-weight:600;color:var(--text-primary)"><?= e($mgr['skype']) ?></div>
        </div>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
      </div>
    </a>
    <?php endif; ?>

    <?php if (!empty($mgr['discord'])): ?>
    <a href="https://discord.com/users/<?= e($mgr['discord']) ?>" target="_blank" style="text-decoration:none">
      <div style="display:flex;align-items:center;gap:14px;background:var(--bg-card);border:1px solid var(--border);border-radius:12px;padding:16px 18px;transition:border-color .15s,box-shadow .15s" onmouseover="this.style.borderColor='#5865F2';this.style.boxShadow='0 0 0 3px rgba(88,101,242,.12)'" onmouseout="this.style.borderColor='var(--border)';this.style.boxShadow='none'">
        <div style="width:38px;height:38px;border-radius:10px;background:rgba(88,101,242,.12);display:flex;align-items:center;justify-content:center;flex-shrink:0">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="#5865F2"><path d="M20.317 4.37a19.791 19.791 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.736 19.736 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057c.002.022.015.043.03.056a19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028c.462-.63.874-1.295 1.226-1.994a.076.076 0 0 0-.041-.106 13.107 13.107 0 0 1-1.872-.892.077.077 0 0 1-.008-.128 10.2 10.2 0 0 0 .372-.292.074.074 0 0 1 .077-.01c3.928 1.793 8.18 1.793 12.062 0a.074.074 0 0 1 .078.01c.12.098.246.198.373.292a.077.077 0 0 1-.006.127 12.299 12.299 0 0 1-1.873.892.077.077 0 0 0-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.839 19.839 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.03z"/></svg>
        </div>
        <div style="flex:1">
          <div style="font-size:10px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.7px;margin-bottom:2px">Discord</div>
          <div style="font-size:14px;font-weight:600;color:var(--text-primary)"><?= e($mgr['discord']) ?></div>
        </div>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
      </div>
    </a>
    <?php endif; ?>

    <?php if (!empty($mgr['phone'])): ?>
    <a href="tel:<?= e($mgr['phone']) ?>" style="text-decoration:none">
      <div style="display:flex;align-items:center;gap:14px;background:var(--bg-card);border:1px solid var(--border);border-radius:12px;padding:16px 18px;transition:border-color .15s,box-shadow .15s" onmouseover="this.style.borderColor='#10b981';this.style.boxShadow='0 0 0 3px rgba(16,185,129,.12)'" onmouseout="this.style.borderColor='var(--border)';this.style.boxShadow='none'">
        <div style="width:38px;height:38px;border-radius:10px;background:rgba(16,185,129,.12);display:flex;align-items:center;justify-content:center;flex-shrink:0">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2"><path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07A19.5 19.5 0 013.07 9.81a19.79 19.79 0 01-3.07-8.68A2 2 0 012 .82h3a2 2 0 012 1.72c.127.96.361 1.903.7 2.81a2 2 0 01-.45 2.11L6.09 8.91a16 16 0 006 6l1.27-1.27a2 2 0 012.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0122 16.92z"/></svg>
        </div>
        <div style="flex:1">
          <div style="font-size:10px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.7px;margin-bottom:2px">Phone</div>
          <div style="font-size:14px;font-weight:600;color:var(--text-primary)"><?= e($mgr['phone']) ?></div>
        </div>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
      </div>
    </a>
    <?php endif; ?>

  </div>

  <!-- Help Notice -->
  <div style="display:flex;gap:12px;align-items:flex-start;background:rgba(124,58,237,.07);border:1px solid rgba(124,58,237,.2);border-radius:12px;padding:16px 18px">
    <div style="width:34px;height:34px;border-radius:10px;background:rgba(124,58,237,.15);display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:1px">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#7c3aed" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 015.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
    </div>
    <div>
      <span style="font-weight:700;color:var(--text-primary);font-size:13px">Need help?</span>
      <span style="font-size:13px;color:var(--text-secondary)"> Your affiliate manager is your dedicated point of contact for offers, payments, and account questions. Reach out via any channel above and we'll get back to you shortly.</span>
    </div>
  </div>

</div>
<?php endif; ?>
