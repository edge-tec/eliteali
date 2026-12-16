<?php
require_once __DIR__ . '/../../core/services/KycComplianceService.php';

$db  = db();
$svc = new KycComplianceService($db);
$uid = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        flash('danger', 'Invalid security token. Please reload and try again.');
        redirect('/affiliate/kyc');
    }
    $frontFile = null;
    if (!empty($_FILES['kyc_doc']['tmp_name']) && is_uploaded_file($_FILES['kyc_doc']['tmp_name'])) {
        $frontFile = [
            'name'  => (string)($_FILES['kyc_doc']['name'] ?? 'front.bin'),
            'bytes' => (string)file_get_contents($_FILES['kyc_doc']['tmp_name']),
        ];
    }
    $backFile = null;
    if (!empty($_FILES['kyc_doc_back']['tmp_name']) && is_uploaded_file($_FILES['kyc_doc_back']['tmp_name'])) {
        $backFile = [
            'name'  => (string)($_FILES['kyc_doc_back']['name'] ?? 'back.bin'),
            'bytes' => (string)file_get_contents($_FILES['kyc_doc_back']['tmp_name']),
        ];
    }
    $selfieFile = null;
    if (!empty($_FILES['kyc_selfie']['tmp_name']) && is_uploaded_file($_FILES['kyc_selfie']['tmp_name'])) {
        $selfieFile = [
            'name'  => (string)($_FILES['kyc_selfie']['name'] ?? 'selfie.bin'),
            'bytes' => (string)file_get_contents($_FILES['kyc_selfie']['tmp_name']),
        ];
    }
    $res = $svc->submitKyc($uid, $_POST, $frontFile, $backFile, $selfieFile);
    flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? 'KYC identity document submitted! Once approved, your payment & withdrawal options will unlock automatically.' : ($res['error'] ?? 'Submission failed.'));
    redirect('/affiliate/kyc');
}

$summary = $svc->getWithdrawableSummary($uid);
$histStmt = $db->prepare("SELECT * FROM affiliate_kyc_submissions WHERE user_id=? ORDER BY id DESC LIMIT 10");
$histStmt->execute([$uid]);
$history = $histStmt->fetchAll();

$idTypeLabels = [
    'national_id'     => 'National ID Card',
    'passport'        => 'Passport',
    'drivers_license' => 'Driving License',
    'business_reg'    => 'Business Registration',
];

$statusBadge = [
    'approved'   => ['badge-approved', 'Verified — Payments Unlocked'],
    'pending'    => ['badge-pending',  'Under Review'],
    'rejected'   => ['badge-rejected', 'Rejected — Re-submit Required'],
    'unverified' => ['badge-rejected', 'Verification Required'],
][$summary['kyc_status']] ?? ['badge-rejected', 'Verification Required'];
$latestRow = $history[0] ?? null;
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>KYC Identity Verification</h1>
    <p>Submit your <strong>National ID Card</strong>, <strong>Passport</strong>, or <strong>Driving License</strong> to verify your account and unlock payment options.</p>
  </div>
  <span class="badge <?= $statusBadge[0] ?>" style="font-size:13px;padding:7px 14px"><?= $statusBadge[1] ?></span>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:20px">
  <div class="stat-card">
    <div class="stat-label">KYC Status</div>
    <div class="stat-value" style="font-size:18px;text-transform:capitalize"><?= e($summary['kyc_status']) ?></div>
    <div class="stat-sub"><?= $summary['kyc_ok'] ? 'Payment option unlocked' : 'Required to unlock payments' ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Total Balance</div>
    <div class="stat-value text-success"><?= formatMoney($summary['total_balance']) ?></div>
    <div class="stat-sub">Approved earnings</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Matured Withdrawable</div>
    <div class="stat-value" style="color:var(--green)"><?= formatMoney($summary['withdrawable_balance']) ?></div>
    <div class="stat-sub">Ready for payout</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Payout Holdback</div>
    <div class="stat-value" style="color:var(--yellow)"><?= formatMoney($summary['held_balance']) ?></div>
    <div class="stat-sub"><?= $summary['hold_days'] > 0 ? "Net-{$summary['hold_days']} hold period" : 'No holdback period' ?></div>
  </div>
</div>

<?php if ($summary['kyc_status'] === 'approved'): ?>
<div class="alert alert-success" style="margin-bottom:20px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
  <div><strong>✓ Identity Verified!</strong> Your KYC verification is approved and all payment &amp; withdrawal options are now unlocked.</div>
  <a href="/affiliate/payments" class="btn btn-primary btn-sm">Go to Payments →</a>
</div>
<?php elseif ($summary['kyc_status'] === 'pending'): ?>
<div class="card" style="margin-bottom:20px;border-color:rgba(245,158,11,0.4)">
  <div class="card-body" style="padding:24px;display:flex;align-items:center;gap:16px;flex-wrap:wrap">
    <div style="width:48px;height:48px;border-radius:12px;background:rgba(245,158,11,0.14);color:var(--yellow);display:flex;align-items:center;justify-content:center;flex-shrink:0">
      <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
    </div>
    <div style="flex:1;min-width:220px">
      <h3 style="margin:0 0 4px;font-size:16px">KYC Verification Under Review</h3>
      <p style="margin:0;color:var(--text-secondary);font-size:13px">
        We have received your <strong><?= e($idTypeLabels[$latestRow['id_type'] ?? ''] ?? 'Identity Document') ?></strong><?= !empty($latestRow['created_at']) ? ' on ' . e($latestRow['created_at']) : '' ?>.
        Our compliance team is reviewing your submission. Your <strong>Payment Method &amp; Withdrawal</strong> options will unlock automatically as soon as it is approved.
      </p>
    </div>
  </div>
</div>
<?php else: ?>
  <?php if ($summary['kyc_status'] === 'rejected' && !empty($latestRow['review_notes'])): ?>
  <div class="alert alert-danger" style="margin-bottom:16px">
    <strong>Previous submission declined:</strong> <?= e($latestRow['review_notes']) ?> — Please upload a clear, valid photo ID below.
  </div>
  <?php else: ?>
  <div class="alert alert-warning" style="margin-bottom:16px">
    <strong>Payment Option Locked:</strong> Complete KYC verification by uploading a clear scan/photo of your <strong>National ID Card</strong>, <strong>Passport</strong>, or <strong>Driving License</strong> to unlock payment method setup and withdrawals.
  </div>
  <?php endif; ?>

<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <span class="card-title">Submit Government Photo ID for Verification</span>
    <span class="badge badge-info">Required to Unlock Payments</span>
  </div>
  <div class="card-body">
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Identity Document Type *</label>
          <select name="id_type" id="kycIdType" class="form-select" required onchange="toggleKycDocSides()">
            <option value="national_id">National ID Card (Front &amp; Back)</option>
            <option value="drivers_license">Driving License (Front &amp; Back)</option>
            <option value="passport">Passport (Bio / Photo Page)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Full Legal Name (as shown on ID) *</label>
          <input type="text" name="legal_name" class="form-control" required value="<?= e(trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: ($user['company'] ?? '')) ?>">
        </div>
        <div class="form-group">
          <label class="form-label">Country (2-letter ISO) *</label>
          <input type="text" name="country" class="form-control" maxlength="2" required value="<?= e(strtoupper($user['country'] ?? 'US')) ?>">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Account Type</label>
          <select name="account_type" class="form-select">
            <option value="individual">Individual / Sole Proprietor</option>
            <option value="company">Registered Company / LLC</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Tax Form Type</label>
          <select name="tax_form_type" class="form-select">
            <option value="W-8BEN">W-8BEN (Non-US Individual)</option>
            <option value="W-8BEN-E">W-8BEN-E (Non-US Company)</option>
            <option value="W-9">W-9 (US Person / Entity)</option>
            <option value="VAT">EU / UK VAT Registration</option>
            <option value="OTHER">National Tax ID / Other</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">ID Number / Tax ID (Encrypted at rest)</label>
          <input type="text" name="tax_id" class="form-control" placeholder="ID / Passport / License or Tax ID" autocomplete="off">
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">Full Residential or Business Address *</label>
        <textarea name="address" class="form-control" rows="2" required placeholder="Street, City, State/Province, Postal Code"></textarea>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label class="form-label" id="kycFrontLabel">Front Side Image — National ID / Driving License (PNG, JPG, WebP, or PDF — max 8 MB) *</label>
          <input type="file" name="kyc_doc" id="kycDocFront" class="form-control" accept=".png,.jpg,.jpeg,.webp,.pdf" required>
        </div>
        <div class="form-group" id="kycBackWrap">
          <label class="form-label" id="kycBackLabel">Back Side Image — National ID / Driving License (PNG, JPG, WebP, or PDF — max 8 MB) *</label>
          <input type="file" name="kyc_doc_back" id="kycDocBack" class="form-control" accept=".png,.jpg,.jpeg,.webp,.pdf" required>
        </div>
      </div>
      <div style="font-size:12px;color:var(--text-muted);margin:-6px 0 14px">Make sure all 4 corners, your full name, photo, and document number are clearly visible. Both Front and Back sides are required for National ID Card and Driving License.</div>
      <div class="form-group">
        <label class="form-label">Selfie Photo Verification (Clear Face / Holding ID — PNG, JPG, or WebP, max 8 MB) *</label>
        <input type="file" name="kyc_selfie" id="kycSelfieInput" class="form-control" accept=".png,.jpg,.jpeg,.webp" capture="user" required onchange="previewKycSelfie(this)">
        <div style="font-size:12px;color:var(--text-muted);margin-top:6px">Take or upload a clear, well-lit selfie photo (preferably holding your ID next to your face without covering any text).</div>
        <img id="kycSelfiePreview" alt="Selfie preview" style="display:none;margin-top:10px;max-height:140px;border-radius:10px;border:1px solid var(--border)">
      </div>
      <button type="submit" class="btn btn-primary">Submit KYC Verification</button>
    </form>
  </div>
</div>
<script>
function previewKycSelfie(inp) {
  var img = document.getElementById('kycSelfiePreview');
  if (!img) return;
  if (inp.files && inp.files[0]) {
    var reader = new FileReader();
    reader.onload = function(e) { img.src = e.target.result; img.style.display = 'block'; };
    reader.readAsDataURL(inp.files[0]);
  } else {
    img.style.display = 'none';
  }
}
function toggleKycDocSides() {
  var sel = document.getElementById('kycIdType');
  var frontLbl = document.getElementById('kycFrontLabel');
  var backWrap = document.getElementById('kycBackWrap');
  var backInp = document.getElementById('kycDocBack');
  if (!sel || !backWrap || !backInp) return;
  var t = sel.value;
  if (t === 'passport') {
    frontLbl.textContent = 'Passport Bio / Photo Page (PNG, JPG, WebP, or PDF — max 8 MB) *';
    backWrap.style.display = 'none';
    backInp.required = false;
    backInp.value = '';
  } else {
    var name = t === 'drivers_license' ? 'Driving License' : 'National ID Card';
    frontLbl.textContent = 'Front Side Image — ' + name + ' (PNG, JPG, WebP, or PDF — max 8 MB) *';
    document.getElementById('kycBackLabel').textContent = 'Back Side Image — ' + name + ' (PNG, JPG, WebP, or PDF — max 8 MB) *';
    backWrap.style.display = '';
    backInp.required = true;
  }
}
toggleKycDocSides();
</script>
<?php endif; ?>

<div class="card">
  <div class="card-header"><span class="card-title">Verification History</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>Legal Name</th><th>ID Document</th><th>Tax Form</th><th>ID / Tax Ref</th><th>Status</th><th>Review Notes</th><th>Submitted</th></tr></thead>
      <tbody>
        <?php if (empty($history)): ?>
        <tr><td colspan="8"><div class="empty-state" style="padding:28px"><p>No KYC submissions yet.</p></div></td></tr>
        <?php else: foreach ($history as $h): ?>
        <tr>
          <td class="mono">#<?= (int)$h['id'] ?></td>
          <td><?= e($h['legal_name']) ?> <span class="text-muted">(<?= e($h['country']) ?>)</span></td>
          <td><span class="badge badge-info"><?= e($idTypeLabels[$h['id_type']] ?? $h['id_type']) ?></span></td>
          <td><?= e($h['tax_form_type']) ?></td>
          <td class="mono"><?= $h['tax_id_last4'] ? '••••' . e($h['tax_id_last4']) : '—' ?></td>
          <td><span class="badge badge-<?= $h['status']==='approved'?'approved':($h['status']==='rejected'?'rejected':'pending') ?>"><?= e($h['status']) ?></span></td>
          <td style="font-size:12px"><?= e($h['review_notes'] ?: '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= e($h['created_at']) ?></td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
