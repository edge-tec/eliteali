<?php
$db = db();

// Lazy-add offers columns that may be missing on older installs (matches migrate.php).
// Each column is checked independently so any single failure doesn't block the others.
$offerColumnDefs = [
    'offer_type'              => "VARCHAR(50) DEFAULT NULL",
    'revenue'                 => "DECIMAL(10,4) NOT NULL DEFAULT 0.0000",
    'thumbnail_url'           => "VARCHAR(512) DEFAULT NULL",
    'auto_hide'               => "TINYINT(1) NOT NULL DEFAULT 0",
    'auto_hide_percent'       => "TINYINT UNSIGNED NOT NULL DEFAULT 0",
    'prelander_id'            => "INT DEFAULT NULL",
    'revshare_percentage'     => "DECIMAL(5,2) NOT NULL DEFAULT 0.00",
    'postback_token'          => "VARCHAR(64) DEFAULT NULL",
    'postback_security'       => "ENUM('none','token','whitelist_ip') NOT NULL DEFAULT 'none'",
    'postback_whitelist_ips'  => "TEXT DEFAULT NULL",
    'direct_tracking_enabled' => "TINYINT(1) NOT NULL DEFAULT 1",
    'failover_offer_id'       => "INT DEFAULT NULL",
    'failover_url'            => "VARCHAR(1024) DEFAULT NULL",
    'click_daily_cap'         => "INT DEFAULT NULL",
    'os_targets'              => "TEXT DEFAULT NULL",
    'browser_targets'         => "TEXT DEFAULT NULL",
    'language_targets'        => "TEXT DEFAULT NULL",
    'language_exclude'        => "TEXT DEFAULT NULL",
    'isp_targets'             => "TEXT DEFAULT NULL",
    'schedule_start_at'       => "DATETIME DEFAULT NULL",
    'schedule_end_at'         => "DATETIME DEFAULT NULL",
    'schedule_timezone'       => "VARCHAR(64) NOT NULL DEFAULT 'UTC'",
    'dayparting_json'         => "TEXT DEFAULT NULL",
    'currency'                => "VARCHAR(10) NOT NULL DEFAULT 'USD'",
    'schedule_override'       => "ENUM('auto','force_on','force_off') NOT NULL DEFAULT 'auto'",
];
foreach ($offerColumnDefs as $col => $def) {
    try { $db->query("SELECT `$col` FROM offers LIMIT 0"); }
    catch (Exception $e) { try { $db->exec("ALTER TABLE offers ADD COLUMN `$col` $def"); } catch (Exception $e2) {} }
}

// Widen offers.payout_type ENUM to include all supported values if any are missing.
// Checked via INFORMATION_SCHEMA so we only ALTER when needed (avoids table rebuild on every page load).
try {
    $payoutColType = $db->query("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
                                 WHERE TABLE_SCHEMA = DATABASE()
                                   AND TABLE_NAME   = 'offers'
                                   AND COLUMN_NAME  = 'payout_type'")->fetchColumn();
    $required = ['CPA','CPL','CPI','CPS','CPC','DOI','SOI','RevShare','PPS','PPL','Trial','Other'];
    $needsWiden = false;
    if ($payoutColType) {
        foreach ($required as $val) {
            if (stripos($payoutColType, "'$val'") === false) { $needsWiden = true; break; }
        }
    }
    if ($needsWiden) {
        $db->exec("ALTER TABLE offers MODIFY COLUMN payout_type ENUM('CPA','CPL','CPI','CPS','CPC','DOI','SOI','RevShare','PPS','PPL','Trial','Other') NOT NULL DEFAULT 'CPA'");
    }
} catch (Exception $e) {}

// Lazy-create offer_landing_pages and offer_payout_rules tables if missing (older installs)
try { $db->query("SELECT 1 FROM offer_landing_pages LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `offer_landing_pages` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `offer_id` INT NOT NULL,
          `name` VARCHAR(255) NOT NULL DEFAULT 'Default',
          `url` VARCHAR(1024) NOT NULL,
          `is_default` TINYINT(1) NOT NULL DEFAULT 0,
          `sort_order` SMALLINT NOT NULL DEFAULT 0,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `offer_id` (`offer_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}
try { $db->query("SELECT 1 FROM offer_payout_rules LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `offer_payout_rules` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `offer_id` INT NOT NULL,
          `rule_type` ENUM('country','device','os') NOT NULL DEFAULT 'country',
          `rule_value` VARCHAR(100) NOT NULL,
          `payout` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `revenue` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `offer_id` (`offer_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}

// Lazy-create offer_goals table for Multi-Goal / Multi-Event Tracking
try { $db->query("SELECT 1 FROM offer_goals LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `offer_goals` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `offer_id` INT NOT NULL,
          `goal_id` VARCHAR(50) NOT NULL,
          `goal_name` VARCHAR(100) NOT NULL,
          `payout` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `revenue` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `payout_type` ENUM('CPA','RevShare','Fixed') NOT NULL DEFAULT 'CPA',
          `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `offer_id` (`offer_id`),
          UNIQUE KEY `offer_goal_uniq` (`offer_id`, `goal_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$id = (int)($_GET['id'] ?? 0);
$search = trim($_GET['q'] ?? '');
$filterStatus = $_GET['status'] ?? 'all';
$filterType   = $_GET['type'] ?? 'all';

$offerTypes = [
    'CPA'     => ['label' => 'CPA',     'desc' => 'Cost Per Action',      'color' => 'purple'],
    'CPL'     => ['label' => 'CPL',     'desc' => 'Cost Per Lead',        'color' => 'cyan'],
    'CPI'     => ['label' => 'CPI',     'desc' => 'Cost Per Install',     'color' => 'green'],
    'CPS'     => ['label' => 'CPS',     'desc' => 'Cost Per Sale',        'color' => 'orange'],
    'CPC'     => ['label' => 'CPC',     'desc' => 'Cost Per Click',       'color' => 'yellow'],
    'DOI'     => ['label' => 'DOI',     'desc' => 'Double Opt-In',        'color' => 'pink'],
    'SOI'     => ['label' => 'SOI',     'desc' => 'Single Opt-In',        'color' => 'info'],
    'RevShare'=> ['label' => 'Rev%',    'desc' => 'Revenue Share',        'color' => 'purple'],
    'PPS'     => ['label' => 'PPS',     'desc' => 'Pay Per Sale',         'color' => 'green'],
    'PPL'     => ['label' => 'PPL',     'desc' => 'Pay Per Lead',         'color' => 'cyan'],
    'Trial'   => ['label' => 'Trial',   'desc' => 'Free Trial',           'color' => 'yellow'],
    'Other'   => ['label' => 'Other',   'desc' => 'Custom',               'color' => 'pending'],
];

// ── POST handler ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/offers'); }

    if ($action === 'save') {
        $pType = array_key_exists($_POST['payout_type'] ?? '', $offerTypes) ? $_POST['payout_type'] : 'CPA';
        $isRevShare = ($pType === 'RevShare');
        // RevShare offers: validate percentage (0–100) and zero the fixed-dollar payout
        // so the conversion-time calculation never accidentally falls back to it.
        $rawPct    = $_POST['revshare_percentage'] ?? '';
        $rsPercent = validateRevSharePercentage($rawPct);
        if ($isRevShare && ($rawPct === '' || !is_numeric($rawPct) || (float)$rawPct < 0 || (float)$rawPct > 100)) {
            flash('danger', 'RevShare percentage must be a number between 0 and 100.');
            redirect('/admin/offers');
        }
        $data = [
            'advertiser_id'   => (int)($_POST['advertiser_id'] ?? 0),
            'name'            => trim($_POST['name'] ?? ''),
            'offer_type'      => trim($_POST['offer_type'] ?? ''),
            'description'     => trim($_POST['description'] ?? ''),
            'preview_url'     => trim($_POST['preview_url'] ?? ''),
            'tracking_url'    => normalizeRedirectUrl($_POST['tracking_url'] ?? ''),
            'payout'          => $isRevShare ? 0.0 : (float)($_POST['payout'] ?? 0),
            'revenue'         => (float)($_POST['revenue'] ?? 0),
            'revshare_percentage' => $isRevShare ? $rsPercent : 0.0,
            'payout_type'     => $pType,
            'category'        => trim($_POST['category'] ?? ''),
            'geo_targets'     => strtoupper(trim(preg_replace('/\s+/', '', $_POST['geo_targets'] ?? ''))),
            'device_targets'  => strtolower(trim($_POST['device_targets'] ?? '')),
            'os_targets'      => trim($_POST['os_targets'] ?? '') ?: null,
            'browser_targets' => trim($_POST['browser_targets'] ?? '') ?: null,
            'language_targets'=> strtolower(trim($_POST['language_targets'] ?? '')) ?: null,
            'language_exclude'=> strtolower(trim($_POST['language_exclude'] ?? '')) ?: null,
            'isp_targets'     => trim($_POST['isp_targets'] ?? '') ?: null,
            'schedule_start_at'=> !empty($_POST['schedule_start_at']) ? trim($_POST['schedule_start_at']) : null,
            'schedule_end_at' => !empty($_POST['schedule_end_at']) ? trim($_POST['schedule_end_at']) : null,
            'schedule_timezone'=> trim($_POST['schedule_timezone'] ?? 'UTC') ?: 'UTC',
            'dayparting_json' => !empty($_POST['dayparting_json']) ? trim($_POST['dayparting_json']) : null,
            'schedule_override'=> in_array($_POST['schedule_override'] ?? '', ['auto','force_on','force_off'], true) ? $_POST['schedule_override'] : 'auto',
            'currency'        => strtoupper(preg_replace('/[^A-Z]/', '', (string)($_POST['currency'] ?? 'USD'))) ?: 'USD',
            'status'          => $_POST['status'] ?? 'active',
            'visibility'      => $_POST['visibility'] ?? 'public',
            'daily_cap'       => $_POST['daily_cap'] ?: null,
            'monthly_cap'     => $_POST['monthly_cap'] ?: null,
            'global_cap'      => $_POST['global_cap'] ?: null,
            'tracking_type'   => $_POST['tracking_type'] ?? 'server',
            'postback_url'    => trim($_POST['postback_url'] ?? ''),
            'require_approval'=> isset($_POST['require_approval']) ? 1 : 0,
            'auto_approve'    => isset($_POST['auto_approve']) ? 1 : 0,
            'auto_hide'       => isset($_POST['auto_hide']) ? 1 : 0,
            'auto_hide_percent'=> min(100, max(0, (int)($_POST['auto_hide_percent'] ?? 0))),
            'cookie_duration' => (int)($_POST['cookie_duration'] ?? 30),
            'postback_token'          => trim($_POST['postback_token'] ?? '') ?: bin2hex(random_bytes(16)),
            'postback_security'       => in_array($_POST['postback_security'] ?? '', ['none','token','whitelist_ip'], true) ? $_POST['postback_security'] : 'none',
            'postback_whitelist_ips'  => trim($_POST['postback_whitelist_ips'] ?? ''),
            'direct_tracking_enabled' => isset($_POST['direct_tracking_enabled']) ? 1 : 0,
            'failover_offer_id'       => !empty($_POST['failover_offer_id']) ? (int)$_POST['failover_offer_id'] : null,
            'failover_url'            => normalizeRedirectUrl($_POST['failover_url'] ?? '') ?: null,
            'click_daily_cap'         => !empty($_POST['click_daily_cap']) ? (int)$_POST['click_daily_cap'] : null,
        ];

        if ($id) {
            $cols = implode('=?,', array_keys($data)) . '=?';
            $db->prepare("UPDATE offers SET $cols WHERE id=?")->execute(array_merge(array_values($data), [$id]));
            try {
                require_once __DIR__ . '/../../core/services/AuditService.php';
                (new AuditService($db))->log((int)($user['id'] ?? 0) ?: null, (string)($user['role'] ?? 'admin'), 'offer.updated', 'offer', (string)$id, null, ['name' => $data['name'], 'payout' => $data['payout'], 'revenue' => $data['revenue'], 'status' => $data['status']], 'Offer updated');
            } catch (Throwable $e) {}
            flash('success', 'Offer updated.');
        } else {
            $cols = implode(',', array_keys($data));
            $ph   = implode(',', array_fill(0, count($data), '?'));
            $db->prepare("INSERT INTO offers ($cols) VALUES ($ph)")->execute(array_values($data));
            $id = (int)$db->lastInsertId();
            try {
                require_once __DIR__ . '/../../core/services/AuditService.php';
                (new AuditService($db))->log((int)($user['id'] ?? 0) ?: null, (string)($user['role'] ?? 'admin'), 'offer.created', 'offer', (string)$id, null, ['name' => $data['name'], 'payout' => $data['payout'], 'revenue' => $data['revenue'], 'status' => $data['status']], 'Offer created');
            } catch (Throwable $e) {}
            flash('success', 'Offer created.');
            // Notify all active affiliates about the new offer
            if ($data['status'] === 'active') {
                try {
                    $newOffer = array_merge($data, ['id' => $id]);
                    $affsList = $db->query("SELECT id, username, email FROM users WHERE role='affiliate' AND status='active' ORDER BY id")->fetchAll();
                    foreach ($affsList as $aff) {
                        try { Mailer::sendNewOfferAvailable($aff, $newOffer); } catch (Exception $ex) {}
                    }
                } catch (Exception $e) {}
            }
        }

        // Save landing pages (with A/B Split-Testing weights)
        try {
            $db->prepare("DELETE FROM offer_landing_pages WHERE offer_id=?")->execute([$id]);
            $lpNames   = $_POST['lp_name']   ?? [];
            $lpUrls    = $_POST['lp_url']    ?? [];
            $lpWeights = $_POST['lp_weight'] ?? [];
            $lpDefault = (int)($_POST['lp_default'] ?? 0);
            foreach ($lpUrls as $i => $lpUrl) {
                $lpUrl = normalizeRedirectUrl($lpUrl);
                if (!$lpUrl) continue;
                $w = max(1, min(1000, (int)($lpWeights[$i] ?? 100)));
                try {
                    $db->prepare("INSERT INTO offer_landing_pages (offer_id, name, url, is_default, sort_order, weight) VALUES (?,?,?,?,?,?)")
                       ->execute([$id, trim($lpNames[$i] ?? 'Landing Page'), $lpUrl, ($i === $lpDefault) ? 1 : 0, $i, $w]);
                } catch (Exception $eW) {
                    $db->prepare("INSERT INTO offer_landing_pages (offer_id, name, url, is_default, sort_order) VALUES (?,?,?,?,?)")
                       ->execute([$id, trim($lpNames[$i] ?? 'Landing Page'), $lpUrl, ($i === $lpDefault) ? 1 : 0, $i]);
                }
            }
        } catch (Exception $e) {
            flash('warning', 'Landing pages were not saved: ' . $e->getMessage());
        }

        // Save payout rules
        try {
            $db->prepare("DELETE FROM offer_payout_rules WHERE offer_id=?")->execute([$id]);
            $prTypes   = $_POST['pr_type']   ?? [];
            $prValues  = $_POST['pr_value']  ?? [];
            $prPayouts = $_POST['pr_payout'] ?? [];
            $prRevs    = $_POST['pr_revenue']?? [];
            foreach ($prValues as $i => $prVal) {
                $prVal = trim($prVal);
                if (!$prVal) continue;
                $db->prepare("INSERT INTO offer_payout_rules (offer_id, rule_type, rule_value, payout, revenue) VALUES (?,?,?,?,?)")
                   ->execute([$id, $prTypes[$i] ?? 'country', strtoupper($prVal), (float)($prPayouts[$i] ?? 0), (float)($prRevs[$i] ?? 0)]);
            }
        } catch (Exception $e) {}

        // Save offer goals (Multi-Event / Multi-Goal Tracking)
        try {
            $db->prepare("DELETE FROM offer_goals WHERE offer_id=?")->execute([$id]);
            $goalIds     = $_POST['goal_id']      ?? [];
            $goalNames   = $_POST['goal_name']    ?? [];
            $goalPayouts = $_POST['goal_payout']  ?? [];
            $goalRevs    = $_POST['goal_revenue'] ?? [];
            $goalTypes   = $_POST['goal_type']    ?? [];
            $goalStatus  = $_POST['goal_status']  ?? [];
            foreach ($goalIds as $i => $gId) {
                $gId = strtolower(trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)$gId)));
                if (!$gId) continue;
                $gName   = trim((string)($goalNames[$i] ?? $gId));
                $gPayout = (float)($goalPayouts[$i] ?? 0);
                $gRev    = (float)($goalRevs[$i] ?? 0);
                $gType   = in_array($goalTypes[$i] ?? '', ['CPA','RevShare','Fixed'], true) ? $goalTypes[$i] : 'CPA';
                $gStat   = ($goalStatus[$i] ?? 'active') === 'paused' ? 'paused' : 'active';
                $db->prepare("INSERT INTO offer_goals (offer_id, goal_id, goal_name, payout, revenue, payout_type, status) VALUES (?,?,?,?,?,?,?)")
                   ->execute([$id, $gId, $gName, $gPayout, $gRev, $gType, $gStat]);
            }
        } catch (Exception $e) {
            error_log('[admin/offers] save goals failed: ' . $e->getMessage());
        }

    } elseif ($action === 'delete' && $id) {
        $db->prepare("DELETE FROM offer_landing_pages WHERE offer_id=?")->execute([$id]);
        $db->prepare("DELETE FROM offer_payout_rules WHERE offer_id=?")->execute([$id]);
        $db->prepare("DELETE FROM offer_goals WHERE offer_id=?")->execute([$id]);
        $db->prepare("DELETE FROM offers WHERE id=?")->execute([$id]);
        flash('success', 'Offer deleted.');
    } elseif ($action === 'toggle' && $id) {
        $db->prepare("UPDATE offers SET status=CASE WHEN status='active' THEN 'paused' ELSE 'active' END WHERE id=?")->execute([$id]);
    } elseif ($action === 'get_link') {
        $oid = (int)($_POST['offer_id'] ?? 0);
        $aid = (int)($_POST['affiliate_id'] ?? 0);
        if (!$oid || !$aid) { flash('danger', 'Select an affiliate.'); redirect('/admin/offers'); }
        $cs = $db->prepare("SELECT id FROM campaigns WHERE offer_id=? AND affiliate_id=?");
        $cs->execute([$oid, $aid]); $existing = $cs->fetch();
        if ($existing) {
            $camId = (int)$existing['id'];
            $created = false;
        } else {
            $db->prepare("INSERT INTO campaigns (offer_id, affiliate_id, status, approved_by, approved_at) VALUES (?,?,?,?,NOW())")
               ->execute([$oid, $aid, 'active', $_SESSION['user_id']]);
            $camId = (int)$db->lastInsertId();
            $created = true;
        }
        $aff = $db->prepare("SELECT username FROM users WHERE id=?"); $aff->execute([$aid]); $aff = $aff->fetch();
        $on = $db->prepare("SELECT name FROM offers WHERE id=?"); $on->execute([$oid]); $on = $on->fetch();
        $_SESSION['generated_link'] = [
            'url'         => getTrackingDomain() . '/go/' . $camId,
            'affiliate'   => $aff['username'] ?? '#'.$aid,
            'offer'       => $on['name'] ?? '#'.$oid,
            'campaign_id' => $camId,
            'created'     => $created,
        ];
        redirect('/admin/offers' . ($filterStatus !== 'all' ? '?status='.$filterStatus : ''));
    }
    redirect('/admin/offers');
}

// Load landing pages + payout rules + goals for editing
$editLandingPages = [];
$editPayoutRules  = [];
$editGoals        = [];
if ($action === 'edit' && $id) {
    try {
        $lp = $db->prepare("SELECT * FROM offer_landing_pages WHERE offer_id=? ORDER BY sort_order"); $lp->execute([$id]); $editLandingPages = $lp->fetchAll();
        $pr = $db->prepare("SELECT * FROM offer_payout_rules WHERE offer_id=? ORDER BY rule_type, rule_value"); $pr->execute([$id]); $editPayoutRules = $pr->fetchAll();
        $og = $db->prepare("SELECT * FROM offer_goals WHERE offer_id=? ORDER BY id ASC"); $og->execute([$id]); $editGoals = $og->fetchAll();
    } catch (Exception $e) {}
}

// Advertisers
$advertisers = $db->query("SELECT id, username, company FROM users WHERE role='advertiser' AND status='active' ORDER BY username")->fetchAll();

// Active affiliates for the "Get Link" feature
$linkAffiliates = $db->query("SELECT id, username, email FROM users WHERE role='affiliate' AND status='active' ORDER BY username")->fetchAll();

// Generated link banner (set by get_link action above)
$generatedLink = $_SESSION['generated_link'] ?? null;
if ($generatedLink) unset($_SESSION['generated_link']);

// Build offers list query
$where = ["1=1"]; $params = [];
if ($filterStatus !== 'all') { $where[] = 'o.status=?'; $params[] = $filterStatus; }
if ($filterType   !== 'all') { $where[] = 'o.payout_type=?'; $params[] = $filterType; }
if ($search) { $where[] = '(o.name LIKE ? OR o.category LIKE ? OR u.username LIKE ?)'; $params = array_merge($params, ["%$search%", "%$search%", "%$search%"]); }
$whereStr = implode(' AND ', $where);

// offer_landing_pages subquery guarded — table may not exist before migrate.php is run
$lpCountSql = "0";
try {
    $db->query("SELECT 1 FROM offer_landing_pages LIMIT 1");
    $lpCountSql = "(SELECT COUNT(*) FROM offer_landing_pages lp WHERE lp.offer_id=o.id)";
} catch (Exception $e) {}

try {
    $offerStmt = $db->prepare("SELECT o.*, u.username as advertiser_name,
        (SELECT COUNT(*) FROM campaigns c WHERE c.offer_id=o.id) as campaign_count,
        (SELECT COUNT(*) FROM conversions c WHERE c.offer_id=o.id AND DATE(c.created_at)=CURDATE()) as today_convs,
        $lpCountSql as lp_count
        FROM offers o LEFT JOIN users u ON o.advertiser_id=u.id WHERE $whereStr ORDER BY o.created_at DESC LIMIT 150");
    $offerStmt->execute($params);
    $offers = $offerStmt->fetchAll();
} catch (Exception $e) {
    // Fallback without lp_count if any subquery fails
    $offerStmt = $db->prepare("SELECT o.*, u.username as advertiser_name,
        (SELECT COUNT(*) FROM campaigns c WHERE c.offer_id=o.id) as campaign_count,
        (SELECT COUNT(*) FROM conversions c WHERE c.offer_id=o.id AND DATE(c.created_at)=CURDATE()) as today_convs,
        0 as lp_count
        FROM offers o LEFT JOIN users u ON o.advertiser_id=u.id WHERE $whereStr ORDER BY o.created_at DESC LIMIT 150");
    $offerStmt->execute($params);
    $offers = $offerStmt->fetchAll();
}

// If editing, pre-fill the form
$editOffer = null;
if ($action === 'edit' && $id) {
    foreach ($offers as $o) { if ($o['id'] == $id) { $editOffer = $o; break; } }
    if (!$editOffer) { $s = $db->prepare("SELECT * FROM offers WHERE id=?"); $s->execute([$id]); $editOffer = $s->fetch(); }
}
?>

<?php if ($generatedLink): ?>
<div class="card" style="margin-bottom:16px;border-left:3px solid var(--green)">
  <div class="card-body" style="padding:14px 18px">
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--green)" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
      <strong style="font-size:13px">Tracking Link Generated</strong>
      <span style="font-size:12px;color:var(--text-muted)">for <strong><?= e($generatedLink['affiliate']) ?></strong> · Offer: <strong><?= e($generatedLink['offer']) ?></strong></span>
      <?php if ($generatedLink['created']): ?>
      <span class="badge badge-info" style="font-size:10px">New campaign #<?= $generatedLink['campaign_id'] ?> created</span>
      <?php else: ?>
      <span class="badge badge-active" style="font-size:10px">Existing campaign #<?= $generatedLink['campaign_id'] ?></span>
      <?php endif; ?>
    </div>
    <div class="copy-field">
      <input type="text" id="genLink" value="<?= e($generatedLink['url']) ?>" class="form-control" readonly style="font-family:monospace;font-size:12px">
      <button class="btn btn-primary btn-sm" data-copy="genLink">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
        Copy
      </button>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Offers</h1>
    <p>Manage all affiliate offers. <?= count($offers) ?> total.</p>
  </div>
  <a href="/admin/offers?action=edit&id=0" class="btn btn-primary">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
    New Offer
  </a>
</div>

<?php if ($action === 'edit'): ?>
<style>
.lp-token-chip {
  display:inline-flex;align-items:center;padding:2px 7px;
  background:rgba(124,58,237,.12);border:1px solid rgba(124,58,237,.28);
  border-radius:4px;font-size:11px;color:var(--purple-light);
  cursor:pointer;font-family:monospace;margin-right:4px;margin-bottom:4px;
  transition:background .15s,border-color .15s;user-select:none;
}
.lp-token-chip:hover { background:rgba(124,58,237,.28);border-color:rgba(124,58,237,.55); }
.lp-url-input:focus  { border-color:var(--purple) !important; }
</style>
<!-- ── FULL-PAGE OFFER EDITOR ────────────────────────────────────────────────── -->
<form method="POST" id="offerEditForm">
  <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="id" value="<?= $id ?>">

  <div style="display:flex;gap:10px 16px;align-items:center;margin-bottom:20px;flex-wrap:wrap">
    <a href="/admin/offers" class="btn btn-secondary">← Back</a>
    <h2 style="font-size:18px;margin:0"><?= $id ? 'Edit Offer #' . $id : 'New Offer' ?></h2>
    <button type="submit" class="btn btn-primary" style="margin-left:auto">Save Offer</button>
  </div>

  <div class="tabs-container" data-tabs>
    <div style="display:flex;gap:4px;margin-bottom:0;background:var(--bg-secondary);border:1px solid var(--border);border-bottom:none;border-radius:var(--radius) var(--radius) 0 0;padding:8px 12px;flex-wrap:wrap">
      <button type="button" class="tab-btn active" data-tab="oTab-general">General</button>
      <button type="button" class="tab-btn" data-tab="oTab-landing">Landing Pages</button>
      <button type="button" class="tab-btn" data-tab="oTab-payout">Payout Rules</button>
      <button type="button" class="tab-btn" data-tab="oTab-goals">Goals / Events <?= !empty($editGoals) ? '<span class="badge badge-purple" style="font-size:10px;margin-left:4px">'.count($editGoals).'</span>' : '' ?></button>
      <button type="button" class="tab-btn" data-tab="oTab-targeting">Targeting & Caps</button>
      <button type="button" class="tab-btn" data-tab="oTab-security">Postback Security & Direct</button>
      <button type="button" class="tab-btn" data-tab="oTab-settings">Settings</button>
    </div>

    <!-- ── TAB: General ── -->
    <div class="tab-content active card" id="oTab-general" style="border-radius:0 var(--radius) var(--radius) var(--radius);border-top:2px solid var(--purple)">
      <div class="card-body">
        <div class="form-row">
          <div class="form-group" style="grid-column:span 2">
            <label>Offer Name *</label>
            <input type="text" name="name" class="form-control" required value="<?= e($editOffer['name'] ?? '') ?>" placeholder="e.g. US Finance Lead DOI">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Advertiser</label>
            <select name="advertiser_id" class="form-select">
              <option value="0">— No Advertiser —</option>
              <?php foreach ($advertisers as $adv): ?>
              <option value="<?= $adv['id'] ?>" <?= ($editOffer['advertiser_id'] ?? 0) == $adv['id'] ? 'selected' : '' ?>><?= e($adv['username']) ?><?= $adv['company'] ? ' (' . e($adv['company']) . ')' : '' ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Category</label>
            <input type="text" name="category" class="form-control" value="<?= e($editOffer['category'] ?? '') ?>" placeholder="Finance, Gaming, Dating, Health…">
          </div>
          <div class="form-group" style="max-width:140px">
            <label>Offer Currency</label>
            <select name="currency" class="form-select">
              <?php $curC = strtoupper((string)($editOffer['currency'] ?? 'USD')); foreach (['USD','EUR','GBP','CAD','AUD','BDT','INR','BRL'] as $cc): ?>
                <option value="<?= $cc ?>" <?= $curC === $cc ? 'selected' : '' ?>><?= $cc ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="form-group">
          <label>Offer Type / Payout Model</label>
          <input type="hidden" name="payout_type" id="offerPayoutTypeHidden" value="<?= e($editOffer['payout_type'] ?? 'CPA') ?>">
          <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:6px" id="offerTypeCards">
            <?php
            $typeIcons = [
              'CPA'=>'🎯','CPL'=>'📋','CPI'=>'📲','CPS'=>'🛒','CPC'=>'👆',
              'DOI'=>'✉️','SOI'=>'📝','RevShare'=>'📊','PPS'=>'💰','PPL'=>'📩','Trial'=>'🆓','Other'=>'⚙️',
            ];
            $currentType = $editOffer['payout_type'] ?? 'CPA';
            foreach ($offerTypes as $key => $ot):
              $active = $currentType === $key;
            ?>
            <button type="button" onclick="selectOfferType('<?= $key ?>')" id="ot_<?= $key ?>"
              style="display:flex;flex-direction:column;align-items:center;gap:4px;padding:10px 14px;border:2px solid <?= $active ? 'var(--purple)' : 'var(--border)' ?>;border-radius:var(--radius-sm);background:<?= $active ? 'rgba(124,58,237,.15)' : 'var(--bg-secondary)' ?>;cursor:pointer;min-width:72px;transition:all .15s">
              <span style="font-size:18px"><?= $typeIcons[$key] ?? '⚙️' ?></span>
              <span style="font-size:12px;font-weight:700;color:<?= $active ? 'var(--purple-light)' : 'var(--text-primary)' ?>" class="ot-label"><?= $ot['label'] ?></span>
              <span style="font-size:10px;color:var(--text-muted)"><?= $ot['desc'] ?></span>
            </button>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="form-group">
          <label>Offer Sub-type / Label <small style="color:var(--text-muted)">(optional, shown to affiliates)</small></label>
          <input type="text" name="offer_type" class="form-control" value="<?= e($editOffer['offer_type'] ?? '') ?>" placeholder="e.g. Email Submit, App Install, CC Submit">
        </div>
        <?php $isRevShareEdit = (($editOffer['payout_type'] ?? 'CPA') === 'RevShare'); ?>
        <div class="form-row">
          <div class="form-group" id="offerPayoutFixedField" style="<?= $isRevShareEdit ? 'display:none' : '' ?>">
            <label>Affiliate Payout ($) *</label>
            <div class="input-group"><span class="input-prefix">$</span>
            <input type="number" step="0.0001" min="0" name="payout" id="offerPayoutFixed" class="form-control" value="<?= e($editOffer['payout'] ?? '0') ?>" <?= $isRevShareEdit ? '' : 'required' ?>></div>
            <small style="color:var(--text-muted);font-size:11px">Amount paid to affiliate per conversion</small>
          </div>
          <div class="form-group" id="offerRevShareField" style="<?= $isRevShareEdit ? '' : 'display:none' ?>">
            <label>RevShare Percentage (%) *</label>
            <div class="input-group">
              <span class="input-prefix">%</span>
              <input type="number" step="0.01" min="0" max="100" name="revshare_percentage" id="offerRevSharePct" class="form-control" value="<?= e($editOffer['revshare_percentage'] ?? '0') ?>" <?= $isRevShareEdit ? 'required' : '' ?>>
            </div>
            <small style="color:var(--text-muted);font-size:11px">Affiliate payout = (Revenue × this %) ÷ 100. Must be 0–100.</small>
          </div>
          <div class="form-group">
            <label>Advertiser Revenue ($) <small style="color:var(--text-muted)" id="offerRevenueHelp"><?= $isRevShareEdit ? '(required for RevShare)' : '(for net profit calc)' ?></small></label>
            <div class="input-group"><span class="input-prefix">$</span>
            <input type="number" step="0.0001" min="0" name="revenue" class="form-control" value="<?= e($editOffer['revenue'] ?? '0') ?>"></div>
            <small style="color:var(--text-muted);font-size:11px" id="offerRevenueHint"><?= $isRevShareEdit ? 'Used as the revenue base for the % calculation.' : 'Used for manager net-profit commission' ?></small>
          </div>
        </div>
        <div class="form-group">
          <label>Primary Tracking URL * <small style="color:var(--text-muted)">(tokens: {click_id} {sub1}–{sub5} {affiliate_id})</small></label>
          <input type="url" name="tracking_url" class="form-control" required value="<?= e($editOffer['tracking_url'] ?? '') ?>" placeholder="https://example.com/lander?cid={click_id}&s1={sub1}">
        </div>
        <div class="form-group">
          <label>Preview URL <small style="color:var(--text-muted)">(shown to affiliates)</small></label>
          <input type="url" name="preview_url" class="form-control" value="<?= e($editOffer['preview_url'] ?? '') ?>" placeholder="https://example.com">
        </div>
        <div class="form-group">
          <label>Description</label>
          <textarea name="description" class="form-control" rows="4" placeholder="Describe the offer, requirements, restrictions…"><?= e($editOffer['description'] ?? '') ?></textarea>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Status</label>
            <select name="status" class="form-select">
              <option value="active"  <?= ($editOffer['status'] ?? '') === 'active'  ? 'selected' : '' ?>>Active</option>
              <option value="paused"  <?= ($editOffer['status'] ?? '') === 'paused'  ? 'selected' : '' ?>>Paused</option>
              <option value="pending" <?= ($editOffer['status'] ?? '') === 'pending' ? 'selected' : '' ?>>Pending</option>
              <option value="expired" <?= ($editOffer['status'] ?? '') === 'expired' ? 'selected' : '' ?>>Expired</option>
            </select>
          </div>
          <div class="form-group">
            <label>Visibility</label>
            <select name="visibility" class="form-select">
              <option value="public"  <?= ($editOffer['visibility'] ?? '') === 'public'  ? 'selected' : '' ?>>Public</option>
              <option value="private" <?= ($editOffer['visibility'] ?? '') === 'private' ? 'selected' : '' ?>>Private</option>
            </select>
          </div>
        </div>
      </div>
    </div>

    <!-- ── TAB: Landing Pages ── -->
    <div class="tab-content card" id="oTab-landing" style="border-radius:0 var(--radius) var(--radius) var(--radius);border-top:2px solid var(--cyan)">
      <div class="card-body">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
          <div>
            <h3 style="font-size:14px;margin:0">Landing Pages</h3>
            <p style="font-size:12px;color:var(--text-muted);margin:4px 0 0">Add multiple landing page variants. Affiliates can choose which to use in campaigns.</p>
          </div>
          <button type="button" class="btn btn-secondary btn-sm" onclick="addLandingPage()">+ Add Landing Page</button>
        </div>

        <!-- Token reference -->
        <div style="background:rgba(124,58,237,.06);border:1px solid rgba(124,58,237,.2);border-radius:var(--radius-sm);padding:10px 14px;margin-bottom:14px;font-size:12px">
          <span style="color:var(--text-muted);margin-right:8px">Available tokens — click to insert into the Tracking URL:</span>
          <?php foreach (['{click_id}','{sub1}','{sub2}','{sub3}','{sub4}','{sub5}','{affiliate_id}','{offer_id}','{geo}','{device}'] as $tok): ?>
          <span class="lp-token-chip" onclick="lpInsertToken(event,'<?= $tok ?>')"><?= $tok ?></span>
          <?php endforeach; ?>
        </div>

        <div id="lpList">
          <?php foreach ($editLandingPages as $i => $lp): ?>
          <div class="lp-row" style="padding:12px;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-sm);margin-bottom:10px">
            <!-- Row 1: name + default + remove -->
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">
              <label style="display:flex;align-items:center;gap:6px;font-size:12px;white-space:nowrap;cursor:pointer">
                <input type="radio" name="lp_default" value="<?= $i ?>" <?= $lp['is_default'] ? 'checked' : '' ?>>
                Default
              </label>
              <input type="text" name="lp_name[]" class="form-control" value="<?= e($lp['name']) ?>" placeholder="Page name" style="flex:1">
              <button type="button" class="btn btn-danger btn-xs" onclick="this.closest('.lp-row').remove()">✕</button>
            </div>
            <!-- Row 2: tracking URL -->
            <div>
              <label style="font-size:11px;font-weight:600;color:var(--text-secondary);display:block;margin-bottom:5px">
                Tracking URL *
                <span style="font-weight:400;color:var(--text-muted);margin-left:4px">(tokens: {click_id} {sub1}–{sub5} {affiliate_id})</span>
              </label>
              <input type="text" name="lp_url[]" class="form-control lp-url-input" value="<?= e($lp['url']) ?>"
                     placeholder="https://example.com/lander?cid={click_id}&aff={affiliate_id}&s1={sub1}">
              <div style="margin-top:6px;display:flex;align-items:center;gap:8px">
                <label style="font-size:11px;color:var(--text-muted);margin:0">A/B Split Weight:</label>
                <input type="number" name="lp_weight[]" class="form-control" style="width:90px;padding:3px 6px;font-size:12px" min="1" max="1000" value="<?= (int)($lp['weight'] ?? 100) ?>">
              </div>
            </div>
          </div>
          <?php endforeach; ?>
          <?php if (empty($editLandingPages)): ?>
          <div id="lpEmpty" style="text-align:center;padding:24px;color:var(--text-muted);font-size:13px">No landing pages yet. Click "Add Landing Page" to add one.</div>
          <?php endif; ?>
        </div>
        <p style="font-size:11px;color:var(--text-muted);margin-top:12px">
          The <strong>Default</strong> landing page Tracking URL is the main URL used when affiliates promote this offer. If none is set as default, the Primary Tracking URL on the General tab is used.
        </p>
      </div>
    </div>

    <!-- ── TAB: Payout Rules ── -->
    <div class="tab-content card" id="oTab-payout" style="border-radius:0 var(--radius) var(--radius) var(--radius);border-top:2px solid var(--green)">
      <div class="card-body">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
          <div>
            <h3 style="font-size:14px;margin:0">Advanced Payout Rules</h3>
            <p style="font-size:12px;color:var(--text-muted);margin:4px 0 0">Override payout per country or device. Rules are applied at conversion time.</p>
          </div>
          <div style="display:flex;gap:6px">
            <button type="button" class="btn btn-secondary btn-sm" onclick="addPayoutRule('country')">+ Country Rule</button>
            <button type="button" class="btn btn-secondary btn-sm" onclick="addPayoutRule('device')">+ Device Rule</button>
          </div>
        </div>

        <table class="data-table" style="margin-bottom:0" id="prTable">
          <thead>
            <tr>
              <th style="width:110px">Type</th>
              <th>Value <small style="font-weight:400;color:var(--text-muted)">(country code or mobile/desktop/tablet)</small></th>
              <th style="width:130px">Payout ($)</th>
              <th style="width:130px">Revenue ($)</th>
              <th style="width:36px"></th>
            </tr>
          </thead>
          <tbody id="prList">
            <?php foreach ($editPayoutRules as $pr): ?>
            <tr class="pr-row">
              <td>
                <select name="pr_type[]" class="form-select form-select-sm">
                  <option value="country" <?= $pr['rule_type']==='country'?'selected':'' ?>>Country</option>
                  <option value="device"  <?= $pr['rule_type']==='device' ?'selected':'' ?>>Device</option>
                  <option value="os"      <?= $pr['rule_type']==='os'     ?'selected':'' ?>>OS</option>
                </select>
              </td>
              <td>
                <input type="text" name="pr_value[]" class="form-control form-control-sm" value="<?= e($pr['rule_value']) ?>" placeholder="US or mobile">
              </td>
              <td>
                <div class="input-group"><span class="input-prefix">$</span>
                <input type="number" step="0.0001" min="0" name="pr_payout[]" class="form-control form-control-sm" value="<?= e($pr['payout']) ?>"></div>
              </td>
              <td>
                <div class="input-group"><span class="input-prefix">$</span>
                <input type="number" step="0.0001" min="0" name="pr_revenue[]" class="form-control form-control-sm" value="<?= e($pr['revenue']) ?>"></div>
              </td>
              <td><button type="button" class="btn btn-danger btn-xs" onclick="this.closest('.pr-row').remove()">✕</button></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php if (empty($editPayoutRules)): ?>
        <div id="prEmpty" style="text-align:center;padding:24px;color:var(--text-muted);font-size:13px">No payout rules. Clicks use the default payout.</div>
        <?php endif; ?>

        <div style="margin-top:16px;padding:12px;background:var(--bg-secondary);border-radius:var(--radius-sm);font-size:12px;color:var(--text-muted)">
          <strong>Country examples:</strong> US, GB, DE, FR, CA, AU, BR, IN &nbsp;·&nbsp;
          <strong>Device values:</strong> desktop, mobile, tablet &nbsp;·&nbsp;
          <strong>OS values:</strong> iOS, Android, Windows, macOS
        </div>
      </div>
    </div>

    <!-- ── TAB: Goals / Events ── -->
    <div class="tab-content card" id="oTab-goals" style="border-radius:0 var(--radius) var(--radius) var(--radius);border-top:2px solid var(--purple)">
      <div class="card-body">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
          <div>
            <h3 style="font-size:14px;margin:0">Multi-Event & Multi-Goal Tracking</h3>
            <p style="font-size:12px;color:var(--text-muted);margin:4px 0 0">Define multiple conversion events per offer (e.g. Lead, Registration, FTD, Sale). Advertisers pass <code>&goal={goal_id}</code> in the postback URL.</p>
          </div>
          <button type="button" class="btn btn-secondary btn-sm" onclick="addOfferGoal()">+ Add Goal</button>
        </div>

        <div id="goalsContainer">
          <?php foreach ($editGoals as $gi => $goal): ?>
          <div class="goal-row" style="display:grid;grid-template-columns:120px 1.5fr 100px 100px 100px 100px 36px;gap:8px;align-items:center;padding:10px;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-sm);margin-bottom:8px">
            <div>
              <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Goal ID *</label>
              <input type="text" name="goal_id[]" class="form-control form-control-sm mono" value="<?= e($goal['goal_id']) ?>" placeholder="e.g. ftd" required>
            </div>
            <div>
              <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Goal Name *</label>
              <input type="text" name="goal_name[]" class="form-control form-control-sm" value="<?= e($goal['goal_name']) ?>" placeholder="First Time Deposit" required>
            </div>
            <div>
              <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Payout ($)</label>
              <input type="number" step="0.0001" name="goal_payout[]" class="form-control form-control-sm" value="<?= e($goal['payout']) ?>">
            </div>
            <div>
              <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Revenue ($)</label>
              <input type="number" step="0.0001" name="goal_revenue[]" class="form-control form-control-sm" value="<?= e($goal['revenue']) ?>">
            </div>
            <div>
              <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Model</label>
              <select name="goal_type[]" class="form-select form-select-sm">
                <option value="CPA" <?= ($goal['payout_type'] ?? '') === 'CPA' ? 'selected' : '' ?>>CPA</option>
                <option value="RevShare" <?= ($goal['payout_type'] ?? '') === 'RevShare' ? 'selected' : '' ?>>RevShare</option>
                <option value="Fixed" <?= ($goal['payout_type'] ?? '') === 'Fixed' ? 'selected' : '' ?>>Fixed</option>
              </select>
            </div>
            <div>
              <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Status</label>
              <select name="goal_status[]" class="form-select form-select-sm">
                <option value="active" <?= ($goal['status'] ?? '') === 'active' ? 'selected' : '' ?>>Active</option>
                <option value="paused" <?= ($goal['status'] ?? '') === 'paused' ? 'selected' : '' ?>>Paused</option>
              </select>
            </div>
            <div style="margin-top:14px">
              <button type="button" class="btn btn-danger btn-xs" onclick="this.closest('.goal-row').remove()">✕</button>
            </div>
          </div>
          <?php endforeach; ?>
        </div>

        <?php if (empty($editGoals)): ?>
        <p id="goalsEmpty" style="font-size:12px;color:var(--text-muted);padding:14px;background:var(--bg-secondary);border-radius:var(--radius-sm);text-align:center;margin:0">
          No secondary goals configured. The default offer payout will apply to standard conversions. Click <strong>+ Add Goal</strong> to track multi-step funnels (e.g. Lead then Sale).
        </p>
        <?php endif; ?>
      </div>
    </div>

    <!-- ── TAB: Targeting & Caps ── -->
    <div class="tab-content card" id="oTab-targeting" style="border-radius:0 var(--radius) var(--radius) var(--radius);border-top:2px solid var(--yellow)">
      <div class="card-body">
        <h3 style="font-size:14px;margin:0 0 16px">GEO & Device Targeting</h3>
        <div class="form-row">
          <div class="form-group">
            <label>GEO Targets <small style="color:var(--text-muted)">(comma-separated ISO codes, empty = worldwide)</small></label>
            <input type="text" name="geo_targets" class="form-control" value="<?= e($editOffer['geo_targets'] ?? '') ?>" placeholder="US,GB,CA,AU,DE,FR">
            <div id="geoPreview" style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px"></div>
          </div>
          <div class="form-group">
            <label>Device Targets <small style="color:var(--text-muted)">(comma-separated, empty = all)</small></label>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:4px">
              <?php foreach (['desktop','mobile','tablet'] as $dev): ?>
              <?php $checked = str_contains($editOffer['device_targets'] ?? '', $dev); ?>
              <label class="form-check">
                <input type="checkbox" name="device_check[]" value="<?= $dev ?>" <?= $checked ? 'checked' : '' ?> onchange="updateDeviceTargets()">
                <div class="form-check-indicator"></div>
                <span class="form-check-label"><?= ucfirst($dev) ?></span>
              </label>
              <?php endforeach; ?>
            </div>
            <input type="hidden" name="device_targets" id="deviceTargetsHidden" value="<?= e($editOffer['device_targets'] ?? '') ?>">
          </div>
        </div>

        <h3 style="font-size:14px;margin:20px 0 12px">Enterprise OS, Browser, Language &amp; ISP Targeting</h3>
        <div class="form-row">
          <div class="form-group">
            <label>OS Targets <small style="color:var(--text-muted)">(comma-separated, e.g. iOS,Android,Windows)</small></label>
            <input type="text" name="os_targets" class="form-control" value="<?= e($editOffer['os_targets'] ?? '') ?>" placeholder="iOS,Android,Windows,macOS">
          </div>
          <div class="form-group">
            <label>Browser Targets <small style="color:var(--text-muted)">(comma-separated, e.g. Chrome,Safari,Firefox)</small></label>
            <input type="text" name="browser_targets" class="form-control" value="<?= e($editOffer['browser_targets'] ?? '') ?>" placeholder="Chrome,Safari,Firefox,Edge">
          </div>
        </div>
        <div class="form-row-3">
          <div class="form-group">
            <label>Allowed Languages <small style="color:var(--text-muted)">(ISO 639-1, e.g. en,es,fr)</small></label>
            <input type="text" name="language_targets" class="form-control" value="<?= e($editOffer['language_targets'] ?? '') ?>" placeholder="en,es,fr">
          </div>
          <div class="form-group">
            <label>Excluded Languages <small style="color:var(--text-muted)">(e.g. ru,zh)</small></label>
            <input type="text" name="language_exclude" class="form-control" value="<?= e($editOffer['language_exclude'] ?? '') ?>" placeholder="ru,zh">
          </div>
          <div class="form-group">
            <label>ISP / Carrier / ASN Targets <small style="color:var(--text-muted)">(comma-separated)</small></label>
            <input type="text" name="isp_targets" class="form-control" value="<?= e($editOffer['isp_targets'] ?? '') ?>" placeholder="Verizon,AT&amp;T,AS7922">
          </div>
        </div>

        <h3 style="font-size:14px;margin:20px 0 12px">Offer Scheduling &amp; Timezone Dayparting (DST-Safe)</h3>
        <div class="form-row-3">
          <div class="form-group">
            <label>Schedule Start <small style="color:var(--text-muted)">(YYYY-MM-DD HH:MM:SS)</small></label>
            <input type="text" name="schedule_start_at" class="form-control" value="<?= e($editOffer['schedule_start_at'] ?? '') ?>" placeholder="2026-01-01 00:00:00">
          </div>
          <div class="form-group">
            <label>Schedule End <small style="color:var(--text-muted)">(YYYY-MM-DD HH:MM:SS)</small></label>
            <input type="text" name="schedule_end_at" class="form-control" value="<?= e($editOffer['schedule_end_at'] ?? '') ?>" placeholder="2026-12-31 23:59:59">
          </div>
          <div class="form-group">
            <label>Schedule Timezone &amp; Override</label>
            <div style="display:flex;gap:8px">
              <input type="text" name="schedule_timezone" class="form-control" value="<?= e($editOffer['schedule_timezone'] ?? 'UTC') ?>" placeholder="America/New_York">
              <select name="schedule_override" class="form-select" style="max-width:140px">
                <option value="auto" <?= ($editOffer['schedule_override'] ?? 'auto') === 'auto' ? 'selected' : '' ?>>Auto</option>
                <option value="force_on" <?= ($editOffer['schedule_override'] ?? '') === 'force_on' ? 'selected' : '' ?>>Force ON</option>
                <option value="force_off" <?= ($editOffer['schedule_override'] ?? '') === 'force_off' ? 'selected' : '' ?>>Force OFF</option>
              </select>
            </div>
          </div>
        </div>
        <div class="form-group">
          <label>Dayparting Windows JSON <small style="color:var(--text-muted)">(optional, e.g. [{"days":[1,2,3,4,5],"start":"09:00","end":"18:00"}])</small></label>
          <input type="text" name="dayparting_json" class="form-control mono" value="<?= e($editOffer['dayparting_json'] ?? '') ?>" placeholder='[{"days":[1,2,3,4,5],"start":"09:00","end":"18:00"}]'>
        </div>

        <h3 style="font-size:14px;margin:20px 0 16px">Conversion & Click Caps</h3>
        <div class="form-row-3">
          <div class="form-group">
            <label>Daily Conversion Cap</label>
            <input type="number" name="daily_cap" class="form-control" value="<?= e($editOffer['daily_cap'] ?? '') ?>" placeholder="Unlimited">
          </div>
          <div class="form-group">
            <label>Monthly Conversion Cap</label>
            <input type="number" name="monthly_cap" class="form-control" value="<?= e($editOffer['monthly_cap'] ?? '') ?>" placeholder="Unlimited">
          </div>
          <div class="form-group">
            <label>Global Conversion Cap</label>
            <input type="number" name="global_cap" class="form-control" value="<?= e($editOffer['global_cap'] ?? '') ?>" placeholder="Unlimited">
          </div>
        </div>
        <div class="form-row" style="margin-top:4px">
          <div class="form-group" style="max-width:300px">
            <label>Daily Click Cap <small style="color:var(--text-muted)">(optional)</small></label>
            <input type="number" name="click_daily_cap" class="form-control" value="<?= e($editOffer['click_daily_cap'] ?? '') ?>" placeholder="Unlimited">
          </div>
        </div>

        <hr style="border:none;border-top:1px solid var(--border-color);margin:20px 0">

        <h3 style="font-size:14px;margin:0 0 6px">Smart Failover & Cap Overflow Routing</h3>
        <p style="font-size:12px;color:var(--text-muted);margin:0 0 16px">Automatically redirect traffic to a backup offer or fallback URL when this offer hits its cap or when a visitor's GEO/Device doesn't match.</p>
        <div class="form-row">
          <div class="form-group">
            <label>Failover Backup Offer</label>
            <select name="failover_offer_id" class="form-select">
              <option value="">— None (Use Fallback URL or 403) —</option>
              <?php foreach ($offers as $fo): if ($fo['id'] == $id) continue; ?>
              <option value="<?= $fo['id'] ?>" <?= ($editOffer['failover_offer_id'] ?? 0) == $fo['id'] ? 'selected' : '' ?>>#<?= $fo['id'] ?> — <?= e($fo['name']) ?> (<?= formatMoney($fo['payout']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Failover / Fallback URL <small style="color:var(--text-muted)">(if no backup offer matches)</small></label>
            <input type="url" name="failover_url" class="form-control" value="<?= e($editOffer['failover_url'] ?? '') ?>" placeholder="https://example.com/smart-fallback">
          </div>
        </div>
      </div>
    </div>

    <!-- ── TAB: Postback Security & Direct Tracking ── -->
    <?php $offerPbToken = !empty($editOffer['postback_token']) ? $editOffer['postback_token'] : bin2hex(random_bytes(16)); ?>
    <div class="tab-content card" id="oTab-security" style="border-radius:0 var(--radius) var(--radius) var(--radius);border-top:2px solid var(--cyan)">
      <div class="card-body">
        <h3 style="font-size:14px;margin:0 0 8px">Postback Security & Authentication</h3>
        <p style="font-size:12px;color:var(--text-muted);margin:0 0 16px">Prevent fraudulent, spoofed, or unauthorized conversions by requiring an authentication token or IP whitelisting for incoming advertiser postbacks.</p>

        <div class="form-row">
          <div class="form-group">
            <label>Security Authentication Mode</label>
            <select name="postback_security" id="pbSecMode" class="form-select" onchange="updateSecUI()">
              <option value="none" <?= ($editOffer['postback_security'] ?? 'none') === 'none' ? 'selected' : '' ?>>None (Standard S2S Postback)</option>
              <option value="token" <?= ($editOffer['postback_security'] ?? '') === 'token' ? 'selected' : '' ?>>Pre-shared Secret Token (&token=...)</option>
              <option value="whitelist_ip" <?= ($editOffer['postback_security'] ?? '') === 'whitelist_ip' ? 'selected' : '' ?>>Advertiser IP Whitelist</option>
            </select>
          </div>
          <div class="form-group" id="secTokenWrap">
            <label>Postback Secret Token</label>
            <div style="display:flex;gap:8px">
              <input type="text" name="postback_token" id="pbSecToken" class="form-control mono" value="<?= e($offerPbToken) ?>">
              <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('pbSecToken').value=Array.from(crypto.getRandomValues(new Uint8Array(16))).map(b=>b.toString(16).padStart(2,'0')).join('');updateSecUrl();">Generate</button>
            </div>
            <small style="color:var(--text-muted)">Verified with timing-attack safe comparison on incoming postbacks.</small>
          </div>
        </div>

        <div class="form-group" id="secIpWrap">
          <label>Advertiser Whitelist IPs <span style="font-weight:400;color:var(--text-muted)">(comma or newline separated)</span></label>
          <textarea name="postback_whitelist_ips" class="form-control mono" rows="2" placeholder="198.51.100.1, 203.0.113.45"><?= e($editOffer['postback_whitelist_ips'] ?? '') ?></textarea>
          <small style="color:var(--text-muted)">If set, only postback requests originating from these IP addresses will be accepted.</small>
        </div>

        <div style="background:var(--bg-secondary);border:1px solid var(--border-color);border-radius:8px;padding:14px;margin:16px 0">
          <p style="font-size:12px;font-weight:600;color:var(--text-primary);margin:0 0 4px">🔐 Authenticated S2S Postback URL Template</p>
          <div style="display:flex;align-items:center;gap:8px">
            <code id="secS2sUrl" style="flex:1;background:var(--bg-primary);border:1px solid var(--border-color);border-radius:6px;padding:8px 10px;font-size:11px;color:var(--cyan);word-break:break-all"><?= getTrackingDomain() ?>/postback/?click_id={click_id}&payout={payout}&token=<?= e($offerPbToken) ?>&goal={goal}</code>
            <button type="button" class="btn btn-secondary btn-xs" onclick="navigator.clipboard.writeText(document.getElementById('secS2sUrl').textContent)">Copy</button>
          </div>
        </div>

        <hr style="border:none;border-top:1px solid var(--border-color);margin:20px 0">

        <h3 style="font-size:14px;margin:0 0 8px">Direct / No-Redirect Tracking (Google / Facebook / TikTok Ads)</h3>
        <p style="font-size:12px;color:var(--text-muted);margin:0 0 12px">Allow affiliates to track traffic on landing pages via the mailszo.com JavaScript SDK without triggering 302 redirect penalties from ad networks.</p>

        <label class="form-check">
          <input type="checkbox" name="direct_tracking_enabled" <?= !isset($editOffer['direct_tracking_enabled']) || $editOffer['direct_tracking_enabled'] ? 'checked' : '' ?>>
          <div class="form-check-indicator"></div>
          <span class="form-check-label"><strong>Enable Direct Tracking API & JS Pixel</strong> for this offer</span>
        </label>
      </div>
    </div>

    <!-- ── TAB: Settings ── -->
    <div class="tab-content card" id="oTab-settings" style="border-radius:0 var(--radius) var(--radius) var(--radius);border-top:2px solid var(--pink)">
      <div class="card-body">
        <div class="form-row">
          <div class="form-group">
            <label>Tracking Type</label>
            <select name="tracking_type" class="form-select">
              <option value="server" <?= ($editOffer['tracking_type'] ?? '') === 'server' ? 'selected' : '' ?>>Server-side</option>
              <option value="pixel"  <?= ($editOffer['tracking_type'] ?? '') === 'pixel'  ? 'selected' : '' ?>>Pixel</option>
              <option value="hybrid" <?= ($editOffer['tracking_type'] ?? '') === 'hybrid' ? 'selected' : '' ?>>Hybrid</option>
            </select>
          </div>
          <div class="form-group">
            <label>Cookie Duration (days)</label>
            <input type="number" name="cookie_duration" class="form-control" value="<?= e($editOffer['cookie_duration'] ?? 30) ?>" min="1">
          </div>
        </div>
        <div style="background:var(--bg-secondary);border:1px solid var(--border-color);border-radius:8px;padding:14px;margin-bottom:14px">
          <p style="font-size:12px;font-weight:600;color:var(--text-primary);margin:0 0 4px">📡 Advertiser S2S Postback URL <span style="font-weight:400;color:var(--text-muted)">(give this to the advertiser)</span></p>
          <p style="font-size:11px;color:var(--text-muted);margin:0 0 8px">The advertiser must fire this URL when a conversion happens on their side. <code>{click_id}</code> must be the value from their tracking URL.</p>
          <div style="display:flex;align-items:center;gap:8px">
            <code id="adminS2sUrl" style="flex:1;background:var(--bg-primary);border:1px solid var(--border-color);border-radius:6px;padding:8px 10px;font-size:11px;color:var(--cyan);word-break:break-all"><?= getTrackingDomain() ?>/postback/?click_id={click_id}&status=approved&payout={payout}&transaction_id={transaction_id}</code>
            <button type="button" class="btn btn-secondary btn-xs" onclick="navigator.clipboard.writeText(document.getElementById('adminS2sUrl').textContent)">Copy</button>
          </div>
        </div>
        <div class="form-group">
          <label>Advertiser Notification Postback URL <span style="font-weight:400;color:var(--text-muted)">(we fire this TO the advertiser — optional)</span></label>
          <input type="text" name="postback_url" class="form-control" value="<?= e($editOffer['postback_url'] ?? '') ?>" placeholder="https://advertiser.com/postback?txid={transaction_id}&status={status}">
          <small style="color:var(--text-muted)">We fire this URL to notify the advertiser when we independently record a conversion. Available macros: <code>{click_id}</code> <code>{transaction_id}</code> <code>{payout}</code> <code>{status}</code> <code>{traffic_source}</code> <code>{source}</code> <code>{sub1}</code>–<code>{sub5}</code></small>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:20px;margin-top:8px">
          <label class="form-check">
            <input type="checkbox" name="require_approval" <?= !empty($editOffer['require_approval']) ? 'checked' : '' ?>>
            <div class="form-check-indicator"></div>
            <span class="form-check-label">Require affiliate approval to run</span>
          </label>
          <label class="form-check">
            <input type="checkbox" name="auto_approve" <?= !empty($editOffer['auto_approve']) ? 'checked' : '' ?>>
            <div class="form-check-indicator"></div>
            <span class="form-check-label">Auto-approve conversions</span>
          </label>
          <label class="form-check">
            <input type="checkbox" name="auto_hide" id="offerAutoHide" onchange="document.getElementById('autoHidePctWrap').style.display=this.checked?'block':'none'" <?= !empty($editOffer['auto_hide']) ? 'checked' : '' ?>>
            <div class="form-check-indicator"></div>
            <span class="form-check-label">Auto-hide conversions</span>
          </label>
        </div>
        <div id="autoHidePctWrap" style="display:<?= !empty($editOffer['auto_hide']) ? 'block' : 'none' ?>;margin-top:12px">
          <div class="form-group" style="max-width:300px;margin:0">
            <label>Hide % (0 = hide all, 1–99 = random %)</label>
            <input type="number" name="auto_hide_percent" class="form-control" min="0" max="100" value="<?= e($editOffer['auto_hide_percent'] ?? 0) ?>">
          </div>
        </div>
      </div>
    </div>
  </div><!-- tabs-container -->

  <div style="margin-top:16px;display:flex;gap:10px">
    <button type="submit" class="btn btn-primary btn-lg">Save Offer</button>
    <a href="/admin/offers" class="btn btn-secondary btn-lg">Cancel</a>
  </div>
</form>

<script>
// ── Landing pages ──────────────────────────────────────────────────────────────
let lpIdx = <?= count($editLandingPages) ?>;
function addLandingPage() {
  document.getElementById('lpEmpty')?.remove();
  const row = document.createElement('div');
  row.className = 'lp-row';
  row.style.cssText = 'padding:12px;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-sm);margin-bottom:10px';
  row.innerHTML = `
    <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">
      <label style="display:flex;align-items:center;gap:6px;font-size:12px;white-space:nowrap;cursor:pointer">
        <input type="radio" name="lp_default" value="${lpIdx}"> Default
      </label>
      <input type="text" name="lp_name[]" class="form-control" placeholder="Landing Page ${lpIdx+1}" style="flex:1">
      <button type="button" class="btn btn-danger btn-xs" onclick="this.closest('.lp-row').remove()">✕</button>
    </div>
    <div>
      <label style="font-size:11px;font-weight:600;color:var(--text-secondary);display:block;margin-bottom:5px">
        Tracking URL *
        <span style="font-weight:400;color:var(--text-muted);margin-left:4px">(tokens: {click_id} {sub1}–{sub5} {affiliate_id})</span>
      </label>
      <input type="text" name="lp_url[]" class="form-control lp-url-input"
             placeholder="https://example.com/lander?cid={click_id}&aff={affiliate_id}&s1={sub1}">
      <div style="margin-top:6px;display:flex;align-items:center;gap:8px">
        <label style="font-size:11px;color:var(--text-muted);margin:0">A/B Split Weight:</label>
        <input type="number" name="lp_weight[]" class="form-control" style="width:90px;padding:3px 6px;font-size:12px" min="1" max="1000" value="100">
      </div>
    </div>`;
  document.getElementById('lpList').appendChild(row);
  lpIdx++;
}

// Insert token at cursor position in the nearest lp-url-input
function lpInsertToken(e, token) {
  // Find the last focused URL input, or the closest one to the clicked chip
  const chip = e.currentTarget || e.target;
  // Try to use the last focused lp-url-input
  const focused = document.activeElement;
  let input = (focused && focused.classList.contains('lp-url-input')) ? focused : null;
  if (!input) {
    // Fall back to the last input in the list
    const all = document.querySelectorAll('.lp-url-input');
    input = all.length ? all[all.length - 1] : null;
  }
  if (!input) return;
  const s = input.selectionStart ?? input.value.length;
  const end = input.selectionEnd ?? s;
  input.value = input.value.slice(0, s) + token + input.value.slice(end);
  input.selectionStart = input.selectionEnd = s + token.length;
  input.focus();
}

// ── Payout rules ──────────────────────────────────────────────────────────────
function addPayoutRule(type) {
  document.getElementById('prEmpty')?.remove();
  const row = document.createElement('tr');
  row.className = 'pr-row';
  row.innerHTML = `
    <td><select name="pr_type[]" class="form-select form-select-sm">
      <option value="country" ${type==='country'?'selected':''}>Country</option>
      <option value="device"  ${type==='device' ?'selected':''}>Device</option>
      <option value="os">OS</option>
    </select></td>
    <td><input type="text" name="pr_value[]" class="form-control form-control-sm" placeholder="${type==='country'?'US, GB, DE…':'desktop / mobile / tablet'}"></td>
    <td><div class="input-group"><span class="input-prefix">$</span><input type="number" step="0.0001" min="0" name="pr_payout[]" class="form-control form-control-sm" value="0"></div></td>
    <td><div class="input-group"><span class="input-prefix">$</span><input type="number" step="0.0001" min="0" name="pr_revenue[]" class="form-control form-control-sm" value="0"></div></td>
    <td><button type="button" class="btn btn-danger btn-xs" onclick="this.closest('.pr-row').remove()">✕</button></td>`;
  document.getElementById('prList').appendChild(row);
}

// ── Offer Type card selector ──────────────────────────────────────────────────
function selectOfferType(key) {
  document.getElementById('offerPayoutTypeHidden').value = key;
  document.querySelectorAll('#offerTypeCards button').forEach(btn => {
    const active = btn.id === 'ot_' + key;
    btn.style.borderColor = active ? 'var(--purple)' : 'var(--border)';
    btn.style.background  = active ? 'rgba(124,58,237,.15)' : 'var(--bg-secondary)';
    btn.querySelector('.ot-label').style.color = active ? 'var(--purple-light)' : 'var(--text-primary)';
  });
  // Toggle fixed-dollar vs RevShare percentage field
  const isRev    = (key === 'RevShare');
  const fixedEl  = document.getElementById('offerPayoutFixedField');
  const revEl    = document.getElementById('offerRevShareField');
  const fixedInp = document.getElementById('offerPayoutFixed');
  const revInp   = document.getElementById('offerRevSharePct');
  const help     = document.getElementById('offerRevenueHelp');
  const hint     = document.getElementById('offerRevenueHint');
  if (fixedEl) fixedEl.style.display = isRev ? 'none' : '';
  if (revEl)   revEl.style.display   = isRev ? '' : 'none';
  if (fixedInp) { fixedInp.required = !isRev; if (isRev) fixedInp.value = '0'; }
  if (revInp)   { revInp.required   = isRev; }
  if (help) help.textContent = isRev ? '(required for RevShare)' : '(for net profit calc)';
  if (hint) hint.textContent = isRev ? 'Used as the revenue base for the % calculation.' : 'Used for manager net-profit commission';
}

// ── Geo preview ───────────────────────────────────────────────────────────────
const COUNTRY_NAMES = {"AF":"Afghanistan","AL":"Albania","DZ":"Algeria","AR":"Argentina","AM":"Armenia","AU":"Australia","AT":"Austria","AZ":"Azerbaijan","BH":"Bahrain","BD":"Bangladesh","BY":"Belarus","BE":"Belgium","BR":"Brazil","BG":"Bulgaria","CA":"Canada","CL":"Chile","CN":"China","CO":"Colombia","HR":"Croatia","CZ":"Czech Republic","DK":"Denmark","EG":"Egypt","EE":"Estonia","FI":"Finland","FR":"France","GE":"Georgia","DE":"Germany","GH":"Ghana","GR":"Greece","GT":"Guatemala","HK":"Hong Kong","HU":"Hungary","IN":"India","ID":"Indonesia","IR":"Iran","IQ":"Iraq","IE":"Ireland","IL":"Israel","IT":"Italy","JP":"Japan","JO":"Jordan","KZ":"Kazakhstan","KE":"Kenya","KR":"South Korea","KW":"Kuwait","LV":"Latvia","LB":"Lebanon","LT":"Lithuania","MY":"Malaysia","MX":"Mexico","MA":"Morocco","NL":"Netherlands","NZ":"New Zealand","NG":"Nigeria","NO":"Norway","OM":"Oman","PK":"Pakistan","PE":"Peru","PH":"Philippines","PL":"Poland","PT":"Portugal","QA":"Qatar","RO":"Romania","RU":"Russia","SA":"Saudi Arabia","RS":"Serbia","SG":"Singapore","SK":"Slovakia","ZA":"South Africa","ES":"Spain","SE":"Sweden","CH":"Switzerland","SY":"Syria","TW":"Taiwan","TH":"Thailand","TN":"Tunisia","TR":"Turkey","UA":"Ukraine","AE":"United Arab Emirates","GB":"United Kingdom","US":"United States","UZ":"Uzbekistan","VN":"Vietnam","YE":"Yemen","ZW":"Zimbabwe"};

function codeToFlag(c) {
  c = c.trim().toUpperCase();
  if (c.length !== 2) return '';
  return String.fromCodePoint(c.charCodeAt(0) + 127397) + String.fromCodePoint(c.charCodeAt(1) + 127397);
}

function updateGeoPreview() {
  const val = document.querySelector('[name="geo_targets"]')?.value || '';
  const preview = document.getElementById('geoPreview');
  if (!preview) return;
  preview.innerHTML = '';
  val.split(',').map(s => s.trim().toUpperCase()).filter(s => s.length === 2).forEach(code => {
    const span = document.createElement('span');
    span.style.cssText = 'display:inline-flex;align-items:center;gap:4px;padding:3px 8px;background:var(--bg-secondary);border:1px solid var(--border);border-radius:20px;font-size:12px';
    span.innerHTML = `${codeToFlag(code)} <span>${COUNTRY_NAMES[code] || code}</span>`;
    preview.appendChild(span);
  });
}

document.querySelector('[name="geo_targets"]')?.addEventListener('input', updateGeoPreview);
updateGeoPreview();

// ── Device targets ─────────────────────────────────────────────────────────────
function updateDeviceTargets() {
  const checked = [...document.querySelectorAll('[name="device_check[]"]:checked')].map(c => c.value);
  document.getElementById('deviceTargetsHidden').value = checked.join(',');
}
updateDeviceTargets();

// ── Offer Goals ───────────────────────────────────────────────────────────────
function addOfferGoal() {
  document.getElementById('goalsEmpty')?.remove();
  const row = document.createElement('div');
  row.className = 'goal-row';
  row.style.cssText = 'display:grid;grid-template-columns:120px 1.5fr 100px 100px 100px 100px 36px;gap:8px;align-items:center;padding:10px;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-sm);margin-bottom:8px';
  row.innerHTML = `
    <div>
      <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Goal ID *</label>
      <input type="text" name="goal_id[]" class="form-control form-control-sm mono" placeholder="e.g. ftd" required>
    </div>
    <div>
      <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Goal Name *</label>
      <input type="text" name="goal_name[]" class="form-control form-control-sm" placeholder="First Time Deposit" required>
    </div>
    <div>
      <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Payout ($)</label>
      <input type="number" step="0.0001" name="goal_payout[]" class="form-control form-control-sm" value="0.0000">
    </div>
    <div>
      <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Revenue ($)</label>
      <input type="number" step="0.0001" name="goal_revenue[]" class="form-control form-control-sm" value="0.0000">
    </div>
    <div>
      <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Model</label>
      <select name="goal_type[]" class="form-select form-select-sm">
        <option value="CPA">CPA</option>
        <option value="RevShare">RevShare</option>
        <option value="Fixed">Fixed</option>
      </select>
    </div>
    <div>
      <label style="font-size:10px;color:var(--text-muted);display:block;margin-bottom:2px">Status</label>
      <select name="goal_status[]" class="form-select form-select-sm">
        <option value="active">Active</option>
        <option value="paused">Paused</option>
      </select>
    </div>
    <div style="margin-top:14px">
      <button type="button" class="btn btn-danger btn-xs" onclick="this.closest('.goal-row').remove()">✕</button>
    </div>`;
  document.getElementById('goalsContainer').appendChild(row);
}

// ── Postback Security UI ──────────────────────────────────────────────────────
function updateSecUI() {
  const mode = document.getElementById('pbSecMode')?.value || 'none';
  const tokenWrap = document.getElementById('secTokenWrap');
  const ipWrap = document.getElementById('secIpWrap');
  if (tokenWrap) tokenWrap.style.display = (mode === 'token' || mode === 'none') ? 'block' : 'none';
  if (ipWrap) ipWrap.style.display = (mode === 'whitelist_ip') ? 'block' : 'none';
  updateSecUrl();
}

function updateSecUrl() {
  const mode = document.getElementById('pbSecMode')?.value || 'none';
  const token = document.getElementById('pbSecToken')?.value || '';
  const domain = '<?= getTrackingDomain() ?>';
  let url = `${domain}/postback/?click_id={click_id}&payout={payout}`;
  if (mode === 'token' && token) {
    url += `&token=${encodeURIComponent(token)}`;
  }
  url += `&goal={goal}`;
  const el = document.getElementById('secS2sUrl');
  if (el) el.textContent = url;
}
updateSecUI();
</script>

<?php else: ?>
<!-- ── OFFERS LIST ────────────────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:12px 16px">
    <form method="GET" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <div class="search-box" style="flex:1;min-width:200px">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
        <input type="text" name="q" class="form-control" placeholder="Search offers…" value="<?= e($search) ?>" style="padding-left:32px">
      </div>
      <select name="status" class="form-select" style="width:130px">
        <option value="all" <?= $filterStatus==='all'?'selected':'' ?>>All Status</option>
        <option value="active" <?= $filterStatus==='active'?'selected':'' ?>>Active</option>
        <option value="paused" <?= $filterStatus==='paused'?'selected':'' ?>>Paused</option>
        <option value="pending" <?= $filterStatus==='pending'?'selected':'' ?>>Pending</option>
      </select>
      <select name="type" class="form-select" style="width:140px">
        <option value="all" <?= $filterType==='all'?'selected':'' ?>>All Types</option>
        <?php foreach ($offerTypes as $k => $ot): ?>
        <option value="<?= $k ?>" <?= $filterType===$k?'selected':'' ?>><?= $ot['label'] ?> — <?= $ot['desc'] ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-secondary">Filter</button>
      <?php if ($search || $filterStatus!=='all' || $filterType!=='all'): ?>
      <a href="/admin/offers" class="btn btn-secondary">Clear</a>
      <?php endif; ?>
      <!-- View toggle -->
      <div style="display:flex;border:1px solid var(--border);border-radius:var(--radius-sm);overflow:hidden;margin-left:auto">
        <button type="button" id="viewList" onclick="setView('list')" title="List View"
          style="padding:6px 10px;border:none;background:var(--bg-secondary);cursor:pointer;display:flex;align-items:center">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
        </button>
        <button type="button" id="viewGrid" onclick="setView('grid')" title="Grid View"
          style="padding:6px 10px;border:none;background:var(--bg-secondary);cursor:pointer;display:flex;align-items:center;border-left:1px solid var(--border)">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/></svg>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- LIST VIEW -->
<div id="offersListView" class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr>
        <th style="width:50px">ID</th>
        <th>Offer</th>
        <th>GEO</th>
        <th>Payout</th>
        <th>Revenue</th>
        <th>Type</th>
        <th>LP</th>
        <th>Campaigns</th>
        <th>Today</th>
        <th>Status</th>
        <th>Actions</th>
      </tr></thead>
      <tbody>
        <?php if (empty($offers)): ?>
        <tr><td colspan="11"><div class="empty-state" style="padding:40px"><p>No offers yet. <a href="/admin/offers?action=edit&id=0" class="btn btn-primary btn-sm">Create first offer</a></p></div></td></tr>
        <?php else: ?>
        <?php foreach ($offers as $o):
            $geos = $o['geo_targets'] ? array_filter(array_map('trim', explode(',', $o['geo_targets']))) : [];
            $typeInfo = $offerTypes[$o['payout_type']] ?? ['label' => $o['payout_type'], 'color' => 'info'];
        ?>
        <tr>
          <td class="mono text-muted" style="font-size:12px">#<?= $o['id'] ?></td>
          <td>
            <div>
              <a href="/admin/offers?action=edit&id=<?= $o['id'] ?>" class="cell-primary" style="text-decoration:none"><?= e($o['name']) ?></a>
              <?php if ($o['offer_type']): ?><div style="font-size:10px;color:var(--text-muted);margin-top:1px"><?= e($o['offer_type']) ?></div><?php endif; ?>
              <div style="font-size:11px;color:var(--text-muted)"><?= e($o['category'] ?: '—') ?></div>
            </div>
          </td>
          <td>
            <?php if (empty($geos)): ?>
            <span style="font-size:11px;color:var(--text-muted)">🌍 All</span>
            <?php else: ?>
            <div style="display:flex;flex-wrap:wrap;gap:3px;max-width:180px">
              <?php foreach (array_slice($geos, 0, 8) as $geo): ?>
              <span title="<?= e(countryName($geo)) ?>" style="font-size:16px;cursor:default"><?= countryFlag($geo) ?></span>
              <?php endforeach; ?>
              <?php if (count($geos) > 8): ?><span style="font-size:11px;color:var(--text-muted);align-self:center">+<?= count($geos)-8 ?></span><?php endif; ?>
            </div>
            <?php endif; ?>
          </td>
          <td>
            <?php if (($o['payout_type'] ?? '') === 'RevShare'):
              $rsPct = (float)($o['revshare_percentage'] ?? 0);
              $rsPay = calculateRevSharePayout((float)($o['revenue'] ?? 0), $rsPct);
            ?>
              <span class="text-success fw-600"><?= $rsPay > 0 ? formatMoney($rsPay) : formatPercent($rsPct) ?></span>
              <div style="font-size:10px;color:var(--text-muted)"><?= formatPercent($rsPct) ?> of revenue</div>
            <?php else: ?>
              <span class="text-success fw-600"><?= formatMoney($o['payout']) ?></span>
            <?php endif; ?>
          </td>
          <td><span style="font-size:12px;color:var(--text-muted)"><?= $o['revenue'] > 0 ? formatMoney($o['revenue']) : '—' ?></span></td>
          <td>
            <span class="badge" style="background:rgba(124,58,237,.15);color:var(--purple-light);font-size:10px" title="<?= e($typeInfo['desc']) ?>">
              <?= e($typeInfo['label']) ?>
            </span>
          </td>
          <td style="text-align:center">
            <span style="font-size:12px;color:<?= $o['lp_count'] > 0 ? 'var(--cyan)' : 'var(--text-muted)' ?>"><?= $o['lp_count'] ?></span>
          </td>
          <td style="text-align:center"><?= number_format($o['campaign_count']) ?></td>
          <td style="text-align:center"><?= number_format($o['today_convs']) ?></td>
          <td>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= $o['id'] ?>">
              <button type="submit" class="badge badge-<?= e($o['status']) ?>" style="cursor:pointer;border:none;background:none;font-size:11px;font-weight:600"><?= e($o['status']) ?></button>
            </form>
          </td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <a href="/admin/offers?action=edit&id=<?= $o['id'] ?>" class="btn btn-secondary btn-xs">Edit</a>
              <button type="button" class="btn btn-success btn-xs" onclick="openGetLink(<?= $o['id'] ?>, '<?= e(addslashes($o['name'])) ?>')">Get Link</button>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $o['id'] ?>">
                <button class="btn btn-danger btn-xs" type="submit" data-confirm="Delete this offer and all its campaigns?">Del</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- GRID VIEW -->
<div id="offersGridView" style="display:none;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:16px">
  <?php if (empty($offers)): ?>
  <div class="empty-state" style="grid-column:1/-1;padding:60px"><p>No offers found.</p></div>
  <?php else: ?>
  <?php foreach ($offers as $o):
    $geos = $o['geo_targets'] ? array_filter(array_map('trim', explode(',', $o['geo_targets']))) : [];
    $typeInfo = $offerTypes[$o['payout_type']] ?? ['label' => $o['payout_type'], 'color' => 'info'];
  ?>
  <div class="card" style="position:relative">
    <div class="card-body">
      <!-- Type badge top-right -->
      <span class="badge" style="position:absolute;top:12px;right:12px;background:rgba(124,58,237,.15);color:var(--purple-light);font-size:10px" title="<?= e($typeInfo['desc'] ?? '') ?>"><?= e($typeInfo['label']) ?></span>

      <!-- Name & category -->
      <a href="/admin/offers?action=edit&id=<?= $o['id'] ?>" style="text-decoration:none">
        <h3 style="font-size:14px;font-weight:700;margin-bottom:3px;padding-right:60px;color:var(--text-primary)"><?= e($o['name']) ?></h3>
      </a>
      <?php if ($o['offer_type']): ?><div style="font-size:10px;color:var(--text-muted);margin-bottom:4px"><?= e($o['offer_type']) ?></div><?php endif; ?>
      <div style="font-size:11px;color:var(--text-muted);margin-bottom:10px"><?= e($o['category'] ?: '—') ?> · <?= e($o['advertiser_name'] ?: '—') ?></div>

      <!-- Geo flags -->
      <?php if ($geos): ?>
      <div style="display:flex;flex-wrap:wrap;gap:3px;margin-bottom:10px">
        <?php foreach (array_slice($geos, 0, 10) as $geo): ?>
        <span title="<?= e(countryName($geo)) ?>" style="font-size:16px"><?= countryFlag($geo) ?></span>
        <?php endforeach; ?>
        <?php if (count($geos) > 10): ?><span style="font-size:11px;color:var(--text-muted);align-self:center">+<?= count($geos)-10 ?></span><?php endif; ?>
      </div>
      <?php else: ?><div style="font-size:11px;color:var(--text-muted);margin-bottom:10px">🌍 Global</div><?php endif; ?>

      <!-- Payout + stats row -->
      <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 0;border-top:1px solid var(--border)">
        <div>
          <?php if (($o['payout_type'] ?? '') === 'RevShare'):
            $rsPct = (float)($o['revshare_percentage'] ?? 0);
            $rsPay = calculateRevSharePayout((float)($o['revenue'] ?? 0), $rsPct);
          ?>
            <div style="font-size:20px;font-weight:800;color:var(--green)"><?= $rsPay > 0 ? formatMoney($rsPay) : formatPercent($rsPct) ?></div>
            <div style="font-size:10px;color:var(--text-muted)"><?= formatPercent($rsPct) ?> RevShare</div>
          <?php else: ?>
            <div style="font-size:20px;font-weight:800;color:var(--green)"><?= formatMoney($o['payout']) ?></div>
            <div style="font-size:10px;color:var(--text-muted)"><?= e($o['payout_type']) ?></div>
          <?php endif; ?>
        </div>
        <div style="text-align:center">
          <div style="font-weight:700"><?= number_format($o['campaign_count']) ?></div>
          <div style="font-size:10px;color:var(--text-muted)">Campaigns</div>
        </div>
        <div style="text-align:center">
          <div style="font-weight:700"><?= number_format($o['today_convs']) ?></div>
          <div style="font-size:10px;color:var(--text-muted)">Today</div>
        </div>
        <div>
          <form method="POST" style="display:inline">
            <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="toggle">
            <input type="hidden" name="id" value="<?= $o['id'] ?>">
            <button type="submit" class="badge badge-<?= e($o['status']) ?>" style="cursor:pointer;border:none;font-size:10px;font-weight:600"><?= e($o['status']) ?></button>
          </form>
        </div>
      </div>

      <!-- Actions -->
      <div style="display:flex;gap:6px;margin-top:10px">
        <a href="/admin/offers?action=edit&id=<?= $o['id'] ?>" class="btn btn-secondary btn-sm" style="flex:1;text-align:center">Edit</a>
        <form method="POST" style="display:inline">
          <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= $o['id'] ?>">
          <button class="btn btn-danger btn-sm" type="submit" data-confirm="Delete this offer?">Del</button>
        </form>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
</div>

<script>
function setView(v) {
  const listEl = document.getElementById('offersListView');
  const gridEl = document.getElementById('offersGridView');
  const btnList = document.getElementById('viewList');
  const btnGrid = document.getElementById('viewGrid');
  if (v === 'grid') {
    listEl.style.display = 'none';
    gridEl.style.display = 'grid';
    btnGrid.style.background = 'var(--purple)';
    btnGrid.style.color = '#fff';
    btnList.style.background = 'var(--bg-secondary)';
    btnList.style.color = '';
  } else {
    listEl.style.display = '';
    gridEl.style.display = 'none';
    btnList.style.background = 'var(--purple)';
    btnList.style.color = '#fff';
    btnGrid.style.background = 'var(--bg-secondary)';
    btnGrid.style.color = '';
  }
  localStorage.setItem('offersView', v);
}
// Restore saved view
(function() {
  const saved = localStorage.getItem('offersView') || 'list';
  setView(saved);
})();

// Get Link modal
function openGetLink(offerId, offerName) {
  document.getElementById('glOfferId').value = offerId;
  document.getElementById('glOfferName').textContent = offerName;
  document.getElementById('glAffiliate').value = '';
  document.getElementById('getLinkModal').classList.add('active');
}
function closeGetLink() {
  document.getElementById('getLinkModal').classList.remove('active');
}
</script>

<!-- Get Link Modal -->
<div class="modal-overlay" id="getLinkModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 class="modal-title">Get Affiliate Tracking Link</h3>
      <button type="button" class="modal-close" onclick="closeGetLink()">&times;</button>
    </div>
    <div class="modal-body">
      <p style="font-size:13px;color:var(--text-muted);margin-bottom:14px">
        Generate or retrieve the tracking link for offer <strong id="glOfferName"></strong> as a specific affiliate. If no campaign exists for that affiliate, one will be created automatically.
      </p>
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="get_link">
        <input type="hidden" name="offer_id" id="glOfferId" value="">
        <div class="form-group">
          <label>Select Affiliate *</label>
          <select name="affiliate_id" id="glAffiliate" class="form-select" required>
            <option value="">— Choose an affiliate —</option>
            <?php foreach ($linkAffiliates as $la): ?>
            <option value="<?= $la['id'] ?>"><?= e($la['username']) ?> <?= e($la['email'] ? ' · ' . $la['email'] : '') ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary" onclick="closeGetLink()">Cancel</button>
          <button type="submit" class="btn btn-primary">Generate Tracking Link</button>
        </div>
      </form>
    </div>
  </div>
</div>

<?php endif; ?>
