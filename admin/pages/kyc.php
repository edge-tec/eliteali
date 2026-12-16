<?php
require_once __DIR__ . '/../../core/services/KycComplianceService.php';

$db  = db();
$svc = new KycComplianceService($db);

// Secure admin-only document download (supports Front, Back & Selfie, never direct public URL)
if (isset($_GET['download_doc'])) {
    $sid  = (int)$_GET['download_doc'];
    $side = (string)($_GET['side'] ?? 'front');
    $col  = ['back' => 'document_back_path', 'selfie' => 'selfie_path'][$side] ?? 'document_path';
    $st = $db->prepare("SELECT {$col} FROM affiliate_kyc_submissions WHERE id=? LIMIT 1");
    $st->execute([$sid]);
    $rel = (string)$st->fetchColumn();
    $abs = $svc->resolveDocumentPath($rel);
    if (!$abs || !is_file($abs)) {
        http_response_code(404);
        exit('Document not found.');
    }
    $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
    $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'pdf' => 'application/pdf'][$ext] ?? 'application/octet-stream';
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="' . basename($abs) . '"');
    readfile($abs);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['action'] ?? '';
    if ($act === 'review_kyc') {
        $sid = (int)($_POST['id'] ?? 0);
        $dec = (string)($_POST['decision'] ?? '');
        $notes = trim((string)($_POST['review_notes'] ?? ''));
        $r = $svc->reviewKyc($sid, $dec, (int)$user['id'], $notes, $user);
        flash($r['ok'] ? 'success' : 'danger', $r['ok'] ? "KYC #{$sid} marked {$dec}." : ($r['error'] ?? 'Failed.'));
    } elseif ($act === 'save_compliance_policy') {
        $reqKyc   = !empty($_POST['kyc_required_for_payout']) ? '1' : '0';
        $holdDays = (string)max(0, min(90, (int)($_POST['default_payout_hold_days'] ?? 0)));
        foreach (['kyc_required_for_payout' => $reqKyc, 'default_payout_hold_days' => $holdDays] as $k => $v) {
            updateSetting($k, $v);
        }
        if (function_exists('managerAuditLog')) {
            managerAuditLog($user, 'compliance.policy_update', 'settings', 'kyc_policy', null, ['kyc_required' => $reqKyc, 'hold_days' => $holdDays], 'Updated KYC & payout holdback policy');
        }
        flash('success', 'Compliance & payout holdback policy saved.');
    } elseif ($act === 'set_aff_hold') {
        $aid = (int)($_POST['affiliate_id'] ?? 0);
        $hd  = $_POST['hold_days'] === '' ? null : max(0, min(90, (int)$_POST['hold_days']));
        if ($aid > 0) {
            $db->prepare("UPDATE users SET payout_hold_days=? WHERE id=? AND role='affiliate'")->execute([$hd, $aid]);
            flash('success', "Updated payout holdback for affiliate #{$aid}.");
        }
    }
    redirect('/admin/kyc');
}

$statusF = (string)($_GET['status'] ?? '');
$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
try {
    foreach ($db->query("SELECT status, COUNT(*) c FROM affiliate_kyc_submissions GROUP BY status") as $row) {
        if (isset($counts[$row['status']])) $counts[$row['status']] = (int)$row['c'];
    }
} catch (Throwable $e) {}

$where = $statusF && in_array($statusF, ['pending', 'approved', 'rejected'], true) ? "WHERE k.status=?" : "";
$st = $db->prepare("SELECT k.*, u.username, u.email, u.payout_hold_days FROM affiliate_kyc_submissions k JOIN users u ON u.id=k.user_id {$where} ORDER BY k.id DESC LIMIT 120");
$st->execute($where ? [$statusF] : []);
$rows = $st->fetchAll();

$kycReq   = setting('kyc_required_for_payout', '1') === '1';
$holdDays = (int)setting('default_payout_hold_days', '0');
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>KYC Verification &amp; Payout Holdbacks</h1>
    <p>Verify affiliate identities, W-9/W-8BEN/VAT tax forms, and configure Net-7/15/30 payout maturation holdbacks.</p>
  </div>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:20px">
  <div class="stat-card">
    <div class="stat-label">Pending Review</div>
    <div class="stat-value" style="color:var(--yellow)"><?= number_format($counts['pending']) ?></div>
    <div class="stat-sub">Awaiting compliance check</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Approved KYC</div>
    <div class="stat-value" style="color:var(--green)"><?= number_format($counts['approved']) ?></div>
    <div class="stat-sub">Verified partners</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Rejected</div>
    <div class="stat-value" style="color:var(--red)"><?= number_format($counts['rejected']) ?></div>
    <div class="stat-sub">Needs re-submission</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Global Holdback</div>
    <div class="stat-value"><?= $holdDays > 0 ? "Net-{$holdDays}" : 'Instant' ?></div>
    <div class="stat-sub"><?= $kycReq ? 'KYC Gate: ENFORCED' : 'KYC Gate: Optional' ?></div>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Global Compliance &amp; Payout Holdback Policy</span></div>
  <div class="card-body">
    <form method="POST" style="display:flex;gap:16px;align-items:flex-end;flex-wrap:wrap">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="save_compliance_policy">
      <label style="display:flex;align-items:center;gap:8px;cursor:pointer;padding:8px 12px;background:var(--bg-input);border:1px solid var(--border);border-radius:8px">
        <input type="checkbox" name="kyc_required_for_payout" value="1" <?= $kycReq ? 'checked' : '' ?>>
        <span style="font-size:13px;font-weight:600">Require Approved KYC (ID Card / Passport / Driving License) to Unlock Affiliate Payments</span>
      </label>
      <div>
        <label class="form-label" style="font-size:12px">Default Payout Holdback Period (Days)</label>
        <input type="number" name="default_payout_hold_days" class="form-control" value="<?= $holdDays ?>" min="0" max="90" style="width:150px">
      </div>
      <button type="submit" class="btn btn-primary btn-sm">Save Compliance Policy</button>
    </form>
  </div>
</div>

<div class="tabs" style="margin-bottom:16px">
  <?php foreach (['' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $k => $lbl): ?>
  <a href="/admin/kyc<?= $k ? '?status=' . $k : '' ?>" class="tab-btn <?= $statusF === $k ? 'active' : '' ?>"><?= $lbl ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>Affiliate</th><th>Legal Entity</th><th>Tax Form / ID</th><th>Document</th><th>Status</th><th>Review Actions</th></tr></thead>
      <tbody>
        <?php if (empty($rows)): ?>
        <tr><td colspan="7"><div class="empty-state" style="padding:36px"><p>No KYC submissions found.</p></div></td></tr>
        <?php else: foreach ($rows as $r): ?>
        <tr>
          <td class="mono">#<?= (int)$r['id'] ?></td>
          <td>
            <div class="cell-primary"><?= e($r['username']) ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e($r['email']) ?></div>
          </td>
          <td>
            <div><?= e($r['legal_name']) ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e(ucfirst($r['account_type'])) ?> · <?= e($r['country']) ?></div>
          </td>
          <td>
            <span class="badge badge-info"><?= e($r['tax_form_type']) ?></span>
            <div class="mono" style="font-size:11px;margin-top:3px"><?= $r['tax_id_last4'] ? '••••' . e($r['tax_id_last4']) : 'No Tax ID' ?></div>
          </td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap;align-items:center">
              <?php if (!empty($r['document_path'])): ?>
              <a href="/admin/kyc?download_doc=<?= (int)$r['id'] ?>&amp;side=front" target="_blank" class="btn btn-secondary btn-xs"><?= !empty($r['document_back_path']) ? 'Front' : 'View ' . e(ucfirst(str_replace('_', ' ', $r['id_type']))) ?></a>
              <?php endif; ?>
              <?php if (!empty($r['document_back_path'])): ?>
              <a href="/admin/kyc?download_doc=<?= (int)$r['id'] ?>&amp;side=back" target="_blank" class="btn btn-secondary btn-xs">Back</a>
              <?php endif; ?>
              <?php if (!empty($r['selfie_path'])): ?>
              <a href="/admin/kyc?download_doc=<?= (int)$r['id'] ?>&amp;side=selfie" target="_blank" class="btn btn-info btn-xs">Selfie</a>
              <?php endif; ?>
              <?php if (empty($r['document_path']) && empty($r['document_back_path']) && empty($r['selfie_path'])): ?>
              <span class="text-muted">None</span>
              <?php endif; ?>
            </div>
            <div style="font-size:11px;color:var(--text-muted);margin-top:3px"><?= e(ucwords(str_replace('_', ' ', $r['id_type']))) ?></div>
          </td>
          <td>
            <span class="badge badge-<?= $r['status']==='approved'?'approved':($r['status']==='rejected'?'rejected':'pending') ?>"><?= e($r['status']) ?></span>
            <?php if (!empty($r['review_notes'])): ?><div style="font-size:11px;color:var(--text-muted);margin-top:3px"><?= e($r['review_notes']) ?></div><?php endif; ?>
          </td>
          <td>
            <form method="POST" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="review_kyc">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <input type="text" name="review_notes" class="form-control" placeholder="Notes..." value="<?= e($r['review_notes'] ?? '') ?>" style="width:140px;height:28px;font-size:12px">
              <button type="submit" name="decision" value="approved" class="btn btn-success btn-xs">Approve</button>
              <button type="submit" name="decision" value="rejected" class="btn btn-danger btn-xs">Reject</button>
            </form>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
