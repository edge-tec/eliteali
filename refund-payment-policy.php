<?php
if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/core/functions.php';
    $siteName      = setting('site_name', 'eliteali.com');
    $siteUrl       = defined('SITE_URL') ? SITE_URL : '';
    $logoPath      = setting('logo_path', '');
    $loginLogoPath = setting('login_logo_path', '');
    $faviconPath   = setting('favicon_path', '/assets/img/favicon.png?v=20261206');
    $footerCopyright   = setting('footer_copyright', 'EdgeSoft Ltd. All Rights Reserved. | ' . strtolower($siteName) . ' CPA Affiliate Network');
    $footerPoweredBy   = setting('footer_powered_by', '');
    $landingCookieTheme = in_array($_COOKIE['pref_theme'] ?? '', ['dark','light']) ? $_COOKIE['pref_theme'] : null;
    $landingGlobalDefault = in_array(setting('default_theme','dark'), ['dark','light']) ? setting('default_theme','dark') : 'dark';
    $landingTheme = $landingCookieTheme ?? $landingGlobalDefault;
} else {
    $siteName = 'eliteali.com'; $siteUrl = ''; $logoPath = ''; $loginLogoPath = '';
    $faviconPath = '';
    $footerCopyright = 'EdgeSoft Ltd. All Rights Reserved. | eliteali.com CPA Affiliate Network';
    $footerPoweredBy = '';
    $landingTheme = 'dark';
}
$navLogo = $loginLogoPath ?: $logoPath;
if (!$navLogo) {
    $navLogo = '/logoo.png';
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= htmlspecialchars($landingTheme) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Refund & Payment Policy — eliteali.com</title>
<?php if ($faviconPath): ?>
<link rel="icon" href="<?= htmlspecialchars($faviconPath) ?>">
<?php else: ?>
<link rel="icon" type="image/png" href="/assets/img/favicon.png?v=20261206">
<link rel="apple-touch-icon" href="/assets/img/favicon.png?v=20261206">
<?php endif; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --p:#7c3aed;--pl:#ec4899;--pd:#5b21b6;
  --cyan:#06b6d4;--green:#10b981;--red:#ef4444;
  --bg:#f9fafb; /* Very light gray background */
  --card:#ffffff;
  --border:#f3f4f6;
  --border2:#e5e7eb;
  --text:#111827;
  --muted:#4b5563;
  --muted2:#6b7280;
  --grad-primary: linear-gradient(135deg, #ec4899, #8b5cf6);
}
html{scroll-behavior:smooth}
body{font-family:'Inter',sans-serif;background:var(--bg);color:var(--text);line-height:1.6;overflow-x:hidden}
a{text-decoration:none}

/* ── NAV ── */
nav{position:fixed;top:0;left:0;right:0;z-index:999;height:68px;
    display:flex;align-items:center;padding:0 6%;gap:32px;
    background:rgba(255,255,255,.9);backdrop-filter:blur(20px);
    border-bottom:1px solid var(--border);transition:.3s}
nav.scrolled{box-shadow:0 4px 20px rgba(0,0,0,.05)}
.nav-logo{font-size:21px;font-weight:900;letter-spacing:-.5px;
  background:var(--grad-primary);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;flex-shrink:0}
.nav-spacer{flex:1}
.nav-actions{display:flex;gap:8px;flex-shrink:0;align-items:center}
.btn{display:inline-flex;align-items:center;gap:7px;padding:10px 22px;border-radius:10px;
     font-size:13.5px;font-weight:600;border:none;cursor:pointer;transition:all .2s;white-space:nowrap}
.btn-ghost{background:transparent;border:1px solid var(--border2);color:var(--muted)}
.btn-ghost:hover{border-color:var(--p);color:var(--p);background:#fff}
.btn-primary{background:var(--grad-primary);color:#fff;
  box-shadow:0 4px 20px rgba(124,58,237,.25)}
.btn-primary:hover{transform:translateY(-2px);box-shadow:0 8px 32px rgba(124,58,237,.35)}
.landing-logo-img{display:block}

/* ── HERO / PAGE HEADER ── */
.page-hero{padding:120px 6% 40px;position:relative;overflow:hidden;background:#fff;border-bottom:1px solid var(--border2)}
.page-hero-inner{max-width:860px;margin:0 auto;position:relative;z-index:1;text-align:center}
.page-hero-eyebrow{display:inline-flex;align-items:center;gap:8px;
  background:rgba(236,72,153,.1);border:1px solid rgba(236,72,153,.2);
  border-radius:24px;padding:5px 14px 5px 10px;font-size:12px;color:#db2777;
  margin-bottom:24px;font-weight:600;letter-spacing:.04em;text-transform:uppercase}
.page-hero-eyebrow::before{content:'';width:7px;height:7px;background:#db2777;border-radius:50%}
.page-hero h1{font-size:clamp(28px,4vw,44px);font-weight:800;line-height:1.2;
  letter-spacing:-1px;margin-bottom:16px;color:#111827}
.page-hero-meta{display:flex;flex-wrap:wrap;justify-content:center;gap:24px;margin-top:24px;padding-top:24px;
  border-top:1px solid var(--border2)}
.page-hero-meta-item{font-size:13px;color:var(--muted2);text-align:left}
.page-hero-meta-item strong{color:var(--text);display:block;font-weight:600;margin-bottom:2px}

/* ── LAYOUT ── */
.tos-layout{max-width:1120px;margin:0 auto;padding:40px 6% 80px;
  display:grid;grid-template-columns:260px 1fr;gap:40px;align-items:start}

/* ── SIDEBAR TOC ── */
.toc-wrap{position:sticky;top:88px;align-self:start;max-height:calc(100vh - 108px);display:flex;flex-direction:column}
.toc{
  background:var(--card);
  border:1px solid var(--border2);
  border-radius:12px;padding:24px;
  box-shadow:0 4px 12px rgba(0,0,0,.02);
  display:flex;flex-direction:column;min-height:0;overflow:hidden}
.toc-title{font-size:11px;font-weight:700;color:var(--text);text-transform:uppercase;
  letter-spacing:.1em;margin:0 0 16px;padding-bottom:16px;border-bottom:1px solid var(--border);
  display:flex;align-items:center;gap:10px;cursor:default;flex-shrink:0}
.toc-title-icon{width:16px;height:16px;color:var(--pl)} /* Pink icon */
.toc-progress{display:none} /* Hidden in this design */
.toc-toggle{display:none}
.toc-scroll{overflow-y:auto;overflow-x:hidden;min-height:0;margin:0 -6px;padding:0 6px;
  scrollbar-width:none;}
.toc-scroll::-webkit-scrollbar{display:none}
.toc-list{list-style:none;display:flex;flex-direction:column;gap:8px;margin:0;padding:0}
.toc-list li{margin:0;padding:0}
.toc-list a{font-size:13px;color:var(--text);display:flex;align-items:center;gap:12px;
  padding:6px;border-radius:8px;transition:all .2s ease;font-weight:500;}
.toc-list a:hover{background:rgba(243,244,246,1)}
.toc-list a.active{font-weight:700;}
.toc-list a.active .toc-num{background:#f3f4f6;}
.toc-num{font-size:10px;color:var(--muted);font-weight:700;font-variant-numeric:tabular-nums;
  background:#f3f4f6;border-radius:12px;padding:4px 8px;flex-shrink:0;min-width:28px;
  text-align:center;}
.toc-text{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;line-height:1.4}
.toc-list a.active .toc-text{white-space:normal}
.toc-footer{display:none}

/* Sidebar Promo Box */
.sidebar-promo{background:var(--grad-primary);border-radius:12px;padding:24px 20px;text-align:center;margin-top:24px;box-shadow:0 8px 24px rgba(139,92,246,.25);position:relative;overflow:hidden}
.sidebar-promo p{color:#fff;font-size:13px;font-weight:600;line-height:1.5;margin:0 0 16px}
.sidebar-promo-btn{display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,.2);color:#fff;border:1px solid rgba(255,255,255,.3);border-radius:8px;padding:8px 16px;font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.05em;cursor:pointer;transition:all .2s;backdrop-filter:blur(5px)}
.sidebar-promo-btn:hover{background:#fff;color:var(--p)}
.sidebar-promo-btn svg{width:12px;height:12px}

/* ── CONTENT ── */
.tos-content{min-width:0;display:flex;flex-direction:column;gap:16px}

.notice-block{background:#fdfaff;border:1px solid #f3e8ff;
  border-radius:12px;padding:24px 32px;margin-bottom:16px;font-size:14px;color:var(--muted);
  line-height:1.8;position:relative;}
.notice-block strong{color:var(--text);font-weight:600;}

/* Accordion Section */
.tos-section{background:var(--card);border:1px solid var(--border2);border-radius:12px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.02);transition:all .3s ease;opacity:0;transform:translateY(20px)}
.tos-section.visible{opacity:1;transform:translateY(0)}
.tos-section.is-open{border-color:rgba(139,92,246,.3);box-shadow:0 8px 24px rgba(139,92,246,.08)}

.accordion-header{display:flex;align-items:center;padding:20px 24px;cursor:pointer;user-select:none;gap:16px;transition:background .2s}
.accordion-header:hover{background:#fbfbfe}

.section-number{font-size:12px;font-weight:800;color:#fff;background:var(--grad-primary);border-radius:8px;padding:5px 12px;flex-shrink:0;letter-spacing:1px}
.tos-section h2{font-size:15px;font-weight:700;color:var(--text);margin:0;flex:1;letter-spacing:0}

.accordion-icon{width:18px;height:18px;color:var(--muted2);transition:transform .3s ease}
.tos-section.is-open .accordion-icon{transform:rotate(180deg);color:var(--p)}

.accordion-content{display:none;padding:0 24px 24px 72px;background:#fff;}
.tos-section.is-open .accordion-content{display:block}

.tos-section h3{font-size:13px;font-weight:700;color:var(--text);margin:24px 0 12px;text-transform:uppercase;letter-spacing:.06em}
.tos-section h3:first-child{margin-top:0}
.tos-section p{font-size:14px;color:var(--muted);line-height:1.75;margin-bottom:14px}
.tos-section p:last-child{margin-bottom:0}

.tos-list{list-style:none;display:flex;flex-direction:column;gap:10px;margin:16px 0}
.tos-list li{font-size:14px;color:var(--muted);line-height:1.65;padding-left:20px;position:relative}
.tos-list li::before{content:'•';position:absolute;left:0;color:var(--pl);font-weight:700;font-size:16px;line-height:1.5}
.tos-list li strong{color:var(--text)}

/* ── FOOTER ── */
footer{padding:40px 6% 28px;border-top:1px solid var(--border2);background:#fff}
.footer-bottom{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;max-width:1120px;margin:0 auto}
.footer-bottom p{font-size:13px;color:var(--muted2)}
.footer-links-row{display:flex;gap:20px;list-style:none;flex-wrap:wrap;justify-content:center}
.footer-links-row a{font-size:13px;color:var(--muted2);transition:.2s}
.footer-links-row a:hover{color:var(--p)}

/* ── RESPONSIVE ── */
@media(max-width:900px){
  .tos-layout{grid-template-columns:1fr;gap:24px;padding:40px 5% 60px}
  .toc-wrap{position:static;margin-bottom:0;max-height:none;display:block}
  .toc{padding:16px 20px;}
  .toc-title{cursor:pointer;margin-bottom:0;padding-bottom:0;border-bottom:none}
  .toc-toggle{display:flex;align-items:center;justify-content:center;width:24px;height:24px;border-radius:6px;background:rgba(124,58,237,.1)}
  .toc[data-open="true"] .toc-title{margin-bottom:16px;padding-bottom:12px;border-bottom:1px solid var(--border2)}
  .toc[data-open="false"] .toc-scroll{display:none}
  .toc-list{display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
  .sidebar-promo{display:none}
  .accordion-content{padding:0 20px 20px 20px}
}
@media(max-width:640px){
  .page-hero{padding:100px 5% 32px}
  .page-hero h1{font-size:28px}
  .page-hero-meta{flex-direction:column;gap:12px}
  .toc-list{grid-template-columns:1fr!important}
  .accordion-header{padding:16px 20px;gap:12px}
  .section-number{padding:4px 10px}
}
</style>
</head>
<body>

<!-- ── NAV ── -->
<nav id="mainNav">
  <a href="/" class="nav-logo">
    <?php if ($navLogo): ?>
    <img src="<?= htmlspecialchars($navLogo) ?>" alt="<?= htmlspecialchars($siteName) ?>" style="max-height:38px;width:auto;display:block" class="landing-logo-img">
    <?php else: ?>
    <?= htmlspecialchars($siteName) ?>
    <?php endif; ?>
  </a>
  <div class="nav-spacer"></div>
  <div class="nav-actions">
    <a href="/login" class="btn btn-ghost">Log In</a>
    <a href="/register" class="btn btn-primary">Get Started</a>
  </div>
</nav>

<!-- ── PAGE HERO ── -->
<div class="page-hero">
  <div class="page-hero-inner">
    <div class="page-hero-eyebrow">Legal</div>
    <h1>Refund & Payment Policy</h1>
    <div class="page-hero-meta">
      <div class="page-hero-meta-item"><strong>Effective Date</strong>May 31, 2026</div>
      <div class="page-hero-meta-item"><strong>Last Updated</strong>May 31, 2026</div>
      <div class="page-hero-meta-item"><strong>Platform</strong><?= htmlspecialchars($siteName) ?> — Global Performance Affiliate Network</div>
    </div>
  </div>
</div>

<!-- ── MAIN LAYOUT ── -->
<div class="tos-layout">

  <!-- Sidebar TOC -->
  <aside class="toc-wrap">
    <nav class="toc" id="toc" data-open="true" aria-label="Table of contents">
      <p class="toc-title" id="tocTitle">
        <span class="toc-title-label">
          <svg class="toc-title-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
          <span>Contents</span>
        </span>
        <button class="toc-toggle" type="button" aria-label="Toggle contents" aria-expanded="true">&#9662;</button>
      </p>
      <div class="toc-progress" aria-hidden="true">
        <div class="toc-progress-bar" id="tocProgress"></div>
      </div>
      <div class="toc-scroll">
        <ul class="toc-list">
<li><a href="#section-1" class="active"><span class="toc-num">01</span> <span class="toc-text">Purpose</span></a></li>
<li><a href="#section-2"><span class="toc-num">02</span> <span class="toc-text">Affiliate Commission Payments</span></a></li>
<li><a href="#section-3"><span class="toc-num">03</span> <span class="toc-text">Payment Methods</span></a></li>
<li><a href="#section-4"><span class="toc-num">04</span> <span class="toc-text">Minimum Payment Threshold</span></a></li>
<li><a href="#section-5"><span class="toc-num">05</span> <span class="toc-text">Payment Schedules</span></a></li>
<li><a href="#section-6"><span class="toc-num">06</span> <span class="toc-text">Payment Holds</span></a></li>
<li><a href="#section-7"><span class="toc-num">07</span> <span class="toc-text">Commission Reversals</span></a></li>
<li><a href="#section-8"><span class="toc-num">08</span> <span class="toc-text">Account Balance Corrections</span></a></li>
<li><a href="#section-9"><span class="toc-num">09</span> <span class="toc-text">Advertiser Payments</span></a></li>
<li><a href="#section-10"><span class="toc-num">10</span> <span class="toc-text">Refund Eligibility</span></a></li>
<li><a href="#section-11"><span class="toc-num">11</span> <span class="toc-text">Non-Refundable Items</span></a></li>
<li><a href="#section-12"><span class="toc-num">12</span> <span class="toc-text">Advertiser Refunds</span></a></li>
<li><a href="#section-13"><span class="toc-num">13</span> <span class="toc-text">Digital Products And Software</span></a></li>
<li><a href="#section-14"><span class="toc-num">14</span> <span class="toc-text">Subscription Services</span></a></li>
<li><a href="#section-15"><span class="toc-num">15</span> <span class="toc-text">Chargebacks And Payment Disputes</span></a></li>
<li><a href="#section-16"><span class="toc-num">16</span> <span class="toc-text">Taxes</span></a></li>
<li><a href="#section-17"><span class="toc-num">17</span> <span class="toc-text">Currency</span></a></li>
<li><a href="#section-18"><span class="toc-num">18</span> <span class="toc-text">Identity Verification</span></a></li>
<li><a href="#section-19"><span class="toc-num">19</span> <span class="toc-text">Fraud Prevention</span></a></li>
<li><a href="#section-20"><span class="toc-num">20</span> <span class="toc-text">Limitation Of Liability</span></a></li>
<li><a href="#section-21"><span class="toc-num">21</span> <span class="toc-text">Governing Law</span></a></li>
<li><a href="#section-22"><span class="toc-num">22</span> <span class="toc-text">Policy Changes</span></a></li>
<li><a href="#section-23"><span class="toc-num">23</span> <span class="toc-text">Contact Information</span></a></li>
</ul>
      </div>
      <div class="toc-footer">
        <button type="button" class="toc-back-top" id="tocBackTop" aria-label="Back to top">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="18 15 12 9 6 15"/></svg>
          <span>Back to top</span>
        </button>
      </div>
    </nav>
    <div class="sidebar-promo">
      <p>Ready to start earning with eliteali.com?</p>
      <a href="/register" class="sidebar-promo-btn">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 2L11 13"/><path d="M22 2L15 22L11 13L2 9L22 2Z"/></svg>
        Join Now
      </a>
    </div>
  </aside>

  <!-- Terms Content -->
  

<main class="tos-content">

<div class="notice-block">
  <strong>Effective Date:</strong> May 31, 2026<br>
  <strong>Company:</strong> eliteali.com Limited<br>
  <strong>Website:</strong> eliteali.com
  <br><br>
  This Refund & Payment Policy ("Policy") governs all payments, commissions, refunds, withdrawals, chargebacks, and related financial transactions conducted through eliteali.com Limited ("eliteali.com," "Company," "we," "our," or "us").
  <br><br>
  By registering for an account, participating in the eliteali.com Network, purchasing services, or receiving payments through the platform, you agree to be bound by this Policy.
</div>

<section class="tos-section is-open" id="section-1">
  <div class="accordion-header">
    <span class="section-number">01</span>
    <h2>Purpose</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>The purpose of this Policy is to establish clear and transparent rules regarding:

<ul class="tos-list">
<li>Affiliate commission payments</li>
<li>Advertiser payments</li>
<li>Platform service fees</li>
<li>Refund requests</li>
<li>Chargebacks</li>
<li>Payment disputes</li>
<li>Account balances</li>
<li>Payment processing procedures</p></li>
</ul>
  </div>
</section>

<section class="tos-section" id="section-2">
  <div class="accordion-header">
    <span class="section-number">02</span>
    <h2>Affiliate Commission Payments</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Affiliates earn commissions only for valid and approved conversions generated in accordance with the:

<ul class="tos-list">
<li>Affiliate Agreement</li>
<li>Anti-Fraud Policy</li>
<li>Advertiser campaign requirements</li>
<li>Applicable laws and regulations</li>
</ul>

Commissions are not considered earned until they have been reviewed, validated, and approved by both eliteali.com and the applicable advertiser.</p>
  </div>
</section>

<section class="tos-section" id="section-3">
  <div class="accordion-header">
    <span class="section-number">03</span>
    <h2>Payment Methods</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com may offer one or more of the following payment methods:

<ul class="tos-list">
<li>Bank Transfer</li>
<li>PayPal</li>
<li>Payoneer</li>
<li>Wise</li>
<li>Cryptocurrency (where available)</li>
<li>Other approved payment solutions</li>
</ul>

eliteali.com reserves the right to add, remove, or modify available payment methods at any time.

Affiliates are responsible for ensuring that payment information remains accurate and up to date.</p>
  </div>
</section>

<section class="tos-section" id="section-4">
  <div class="accordion-header">
    <span class="section-number">04</span>
    <h2>Minimum Payment Threshold</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Payments may be subject to a minimum withdrawal threshold established by eliteali.com.

If an account balance does not meet the required threshold, funds will remain in the account until the threshold is reached.

Current payment thresholds may be displayed within the affiliate dashboard and may be modified at any time.</p>
  </div>
</section>

<section class="tos-section" id="section-5">
  <div class="accordion-header">
    <span class="section-number">05</span>
    <h2>Payment Schedules</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Unless otherwise agreed in writing, payments may be processed according to one of the following schedules:

<ul class="tos-list">
<li>Weekly</li>
<li>Bi-Weekly</li>
<li>Net-15</li>
<li>Net-30</li>
<li>Net-45</li>
<li>Net-60</li>
</ul>

Payment schedules may vary based on:

<ul class="tos-list">
<li>Advertiser payment terms</li>
<li>Traffic quality reviews</li>
<li>Affiliate account status</li>
<li>Risk assessments</li>
</ul>

eliteali.com does not guarantee specific payment dates.</p>
  </div>
</section>

<section class="tos-section" id="section-6">
  <div class="accordion-header">
    <span class="section-number">06</span>
    <h2>Payment Holds</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com reserves the right to place payments on hold for review when:

<ul class="tos-list">
<li>Fraudulent activity is suspected</li>
<li>Traffic quality concerns arise</li>
<li>Identity verification is incomplete</li>
<li>Advertiser validation is pending</li>
<li>Chargeback risks exist</li>
<li>Compliance investigations are ongoing</li>
</ul>

Payment holds may remain in effect until the investigation has been completed.</p>
  </div>
</section>

<section class="tos-section" id="section-7">
  <div class="accordion-header">
    <span class="section-number">07</span>
    <h2>Commission Reversals</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com reserves the right to reverse, cancel, or deduct commissions associated with:

<ul class="tos-list">
<li>Fraudulent conversions</li>
<li>Invalid leads</li>
<li>Duplicate leads</li>
<li>Advertiser rejections</li>
<li>Chargebacks</li>
<li>Compliance violations</li>
<li>Technical errors</li>
<li>Tracking inaccuracies</li>
</ul>

Commission reversals may occur before or after payment if fraudulent or invalid activity is subsequently identified.</p>
  </div>
</section>

<section class="tos-section" id="section-8">
  <div class="accordion-header">
    <span class="section-number">08</span>
    <h2>Account Balance Corrections</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com reserves the right to correct account balances when errors are identified, including:

<ul class="tos-list">
<li>Duplicate commission payments</li>
<li>Reporting inaccuracies</li>
<li>Technical malfunctions</li>
<li>Calculation errors</li>
<li>Fraud-related adjustments</li>
</ul>

Such corrections may result in increases or decreases to account balances.</p>
  </div>
</section>

<section class="tos-section" id="section-9">
  <div class="accordion-header">
    <span class="section-number">09</span>
    <h2>Advertiser Payments</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Advertisers purchasing services or campaigns through eliteali.com agree to:

<ul class="tos-list">
<li>Maintain sufficient account balances</li>
<li>Pay invoices on time</li>
<li>Provide accurate billing information</li>
<li>Comply with contractual payment obligations</li>
</ul>

Failure to pay outstanding balances may result in:

<ul class="tos-list">
<li>Campaign suspension</li>
<li>Account restriction</li>
<li>Collection actions</li>
<li>Legal proceedings</p></li>
</ul>
  </div>
</section>

<section class="tos-section" id="section-10">
  <div class="accordion-header">
    <span class="section-number">10</span>
    <h2>Refund Eligibility</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Refund requests may be considered only under the circumstances described in this Policy.

Refund approval remains at the sole discretion of eliteali.com.

Refund requests must be submitted in writing to:

<strong><a href="mailto:billing@eliteali.com" style="color:var(--p)">billing@eliteali.com</a></strong></p>
  </div>
</section>

<section class="tos-section" id="section-11">
  <div class="accordion-header">
    <span class="section-number">11</span>
    <h2>Non-Refundable Items</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Unless required by law, the following are generally non-refundable:

<ul class="tos-list">
<li>Affiliate commissions already paid</li>
<li>Advertising spend already delivered</li>
<li>Completed marketing services</li>
<li>Traffic already received</li>
<li>Setup fees</li>
<li>Account activation fees</li>
<li>Subscription fees already used</li>
<li>Custom development services</li>
<li>Consulting services</li>
<li>Digital products after delivery</p></li>
</ul>
  </div>
</section>

<section class="tos-section" id="section-12">
  <div class="accordion-header">
    <span class="section-number">12</span>
    <h2>Advertiser Refunds</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Advertisers may request refunds for unused account balances under the following conditions:

<h3>Eligible Circumstances</h3>

<ul class="tos-list">
<li>Duplicate payments</li>
<li>Billing errors</li>
<li>Unauthorized transactions</li>
<li>Unused prepaid balances</li>
</ul>

Approved refunds may be subject to:

<ul class="tos-list">
<li>Verification procedures</li>
<li>Administrative processing fees</li>
<li>Outstanding obligations owed to affiliates</li>
</ul>

eliteali.com reserves the right to deny refund requests where campaign services have already been delivered.</p>
  </div>
</section>

<section class="tos-section" id="section-13">
  <div class="accordion-header">
    <span class="section-number">13</span>
    <h2>Digital Products And Software</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Where eliteali.com sells software, digital products, licenses, or downloadable content:

<ul class="tos-list">
<li>All sales are generally final.</li>
<li>Refunds may be provided only where required by applicable law.</li>
<li>Access to products may be revoked if a refund is granted.</p></li>
</ul>
  </div>
</section>

<section class="tos-section" id="section-14">
  <div class="accordion-header">
    <span class="section-number">14</span>
    <h2>Subscription Services</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>For subscription-based services:

<ul class="tos-list">
<li>Fees are billed in advance.</li>
<li>Cancellation prevents future billing.</li>
<li>Previously billed subscription periods are generally non-refundable.</li>
</ul>

Where required by applicable law, statutory cancellation rights may apply.</p>
  </div>
</section>

<section class="tos-section" id="section-15">
  <div class="accordion-header">
    <span class="section-number">15</span>
    <h2>Chargebacks And Payment Disputes</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Users agree to contact eliteali.com before initiating a chargeback or payment dispute.

If a chargeback is initiated:

<ul class="tos-list">
<li>Account access may be suspended.</li>
<li>Outstanding balances may become immediately due.</li>
<li>Future participation may be restricted.</li>
</ul>

Fraudulent or abusive chargebacks may result in permanent account termination.</p>
  </div>
</section>

<section class="tos-section" id="section-16">
  <div class="accordion-header">
    <span class="section-number">16</span>
    <h2>Taxes</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Users are responsible for all applicable taxes, including but not limited to:

<ul class="tos-list">
<li>Income tax</li>
<li>Value Added Tax (VAT)</li>
<li>Goods and Services Tax (GST)</li>
<li>Withholding taxes</li>
<li>Local tax obligations</li>
</ul>

eliteali.com may collect or remit taxes where required by law.</p>
  </div>
</section>

<section class="tos-section" id="section-17">
  <div class="accordion-header">
    <span class="section-number">17</span>
    <h2>Currency</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Payments may be issued in one or more supported currencies, including:

<ul class="tos-list">
<li>USD</li>
<li>GBP</li>
<li>EUR</li>
</ul>

Currency conversion rates and processing fees imposed by payment providers are the responsibility of the recipient unless otherwise stated.</p>
  </div>
</section>

<section class="tos-section" id="section-18">
  <div class="accordion-header">
    <span class="section-number">18</span>
    <h2>Identity Verification</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com may require identity verification before processing payments.

Verification may include:

<ul class="tos-list">
<li>Government-issued identification</li>
<li>Proof of address</li>
<li>Business registration documents</li>
<li>Tax documentation</li>
</ul>

Failure to complete verification may result in payment delays or account restrictions.</p>
  </div>
</section>

<section class="tos-section" id="section-19">
  <div class="accordion-header">
    <span class="section-number">19</span>
    <h2>Fraud Prevention</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com reserves the right to:

<ul class="tos-list">
<li>Review transactions</li>
<li>Investigate suspicious activity</li>
<li>Delay payments</li>
<li>Reverse commissions</li>
<li>Suspend accounts</li>
</ul>

All fraud investigations shall be conducted in accordance with the Anti-Fraud Policy.</p>
  </div>
</section>

<section class="tos-section" id="section-20">
  <div class="accordion-header">
    <span class="section-number">20</span>
    <h2>Limitation Of Liability</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>To the maximum extent permitted by law, eliteali.com shall not be liable for:

<ul class="tos-list">
<li>Delayed payments</li>
<li>Payment processor failures</li>
<li>Banking errors</li>
<li>Currency fluctuations</li>
<li>Third-party financial institution actions</li>
<li>Loss of profits</li>
<li>Indirect or consequential damages</p></li>
</ul>
  </div>
</section>

<section class="tos-section" id="section-21">
  <div class="accordion-header">
    <span class="section-number">21</span>
    <h2>Governing Law</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>For users located in the United Kingdom, this Policy shall be governed by the laws of <strong>England and Wales</strong>.

For users located in the United States, this Policy shall be governed by the laws of the <strong>State of Delaware</strong>, without regard to conflict of law principles.

Any disputes arising under this Policy shall be subject to the exclusive jurisdiction of the applicable courts or arbitration forums selected by eliteali.com.</p>
  </div>
</section>

<section class="tos-section" id="section-22">
  <div class="accordion-header">
    <span class="section-number">22</span>
    <h2>Policy Changes</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com reserves the right to amend this Refund & Payment Policy at any time.

Changes will become effective immediately upon publication on the eliteali.com website unless otherwise required by law.

Continued use of the platform constitutes acceptance of any revised Policy.</p>
  </div>
</section>

<section class="tos-section" id="section-23">
  <div class="accordion-header">
    <span class="section-number">23</span>
    <h2>Contact Information</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <h3>Billing Department</h3>

<strong>eliteali.com Limited</strong>
Website: eliteali.com
Email: <a href="mailto:billing@eliteali.com" style="color:var(--p)">billing@eliteali.com</a>

<h3>General Support</h3>

Email: <a href="mailto:support@eliteali.com" style="color:var(--p)">support@eliteali.com</a>
  </div>
</section>

<div class="notice-block" style="margin-top:24px;">
  <strong>By using eliteali.com, creating an account, purchasing services, funding advertising campaigns, or receiving affiliate commissions, you acknowledge that you have read, understood, and agreed to this Refund & Payment Policy.</strong>
</div>

</main>
</div>

<!-- ── FOOTER ── -->
<footer>
  <div class="footer-bottom" style="display:flex;flex-direction:column;align-items:center;gap:12px;text-align:center">
    <ul class="footer-links-row" style="display:flex;gap:16px 20px;list-style:none;flex-wrap:wrap;justify-content:center">
      <li><a href="/">Home</a></li>
      <li><a href="/terms-of-service">Terms of Service</a></li>
      <li><a href="/privacy-policy">Privacy Policy</a></li>
      <li><a href="/affiliate-agreement">Affiliate Agreement</a></li>
      <li><a href="/anti-fraud-policy">Anti-Fraud Policy</a></li>
      <li><a href="/gdpr-compliance-policy">GDPR Compliance</a></li>
      <li><a href="/refund-payment-policy" class="active-link">Refund Policy</a></li>
      <li><a href="/cookie-policy">Cookie Policy</a></li>
      <li><a href="/dashboard-disclaimers">Dashboard Disclaimers</a></li>
    </ul>
    <p style="font-size:13px;color:var(--muted);margin-top:4px">&copy; <?= date('Y') ?> <?= htmlspecialchars($siteName) ?>. <?= htmlspecialchars($footerCopyright) ?></p>
  </div>
</footer>
<script>
// TOC Toggle for Mobile
const toc = document.getElementById('toc');
const tocTitle = document.getElementById('tocTitle');
if(tocTitle) {
  tocTitle.addEventListener('click', () => {
    if(window.innerWidth <= 900) {
      const isOpen = toc.getAttribute('data-open') === 'true';
      toc.setAttribute('data-open', !isOpen);
      toc.querySelector('.toc-toggle').setAttribute('aria-expanded', !isOpen);
    }
  });
}

// Reveal animations on scroll
const ro = new IntersectionObserver(entries => {
  entries.forEach(e => {
    if(e.isIntersecting) {
      e.target.classList.add('visible');
      ro.unobserve(e.target);
    }
  });
}, { threshold: 0.05, rootMargin: '0px 0px -50px 0px' });
document.querySelectorAll('.tos-section, .notice-block').forEach(el => ro.observe(el));

// Accordion Logic
document.querySelectorAll('.accordion-header').forEach(header => {
  header.addEventListener('click', () => {
    const section = header.parentElement;
    const isOpen = section.classList.contains('is-open');
    
    // Optional: close others (uncomment if you want only one open at a time)
    // document.querySelectorAll('.tos-section').forEach(s => s.classList.remove('is-open'));
    
    if (!isOpen) {
      section.classList.add('is-open');
    } else {
      section.classList.remove('is-open');
    }
  });
});

// TOC Scroll Spy and Progress
const sections = document.querySelectorAll('.tos-section');
const tocLinks = document.querySelectorAll('.toc-list a');
const tocProgress = document.getElementById('tocProgress');

const observer = new IntersectionObserver((entries) => {
  entries.forEach(entry => {
    if (entry.isIntersecting) {
      const id = entry.target.getAttribute('id');
      tocLinks.forEach(link => {
        if (link.getAttribute('href') === `#${id}`) {
          link.classList.add('active');
        } else {
          link.classList.remove('active');
        }
      });
    }
  });
}, { rootMargin: '-10% 0px -80% 0px' });

sections.forEach(section => observer.observe(section));

// Smooth Scroll for TOC
tocLinks.forEach(link => {
  link.addEventListener('click', (e) => {
    e.preventDefault();
    const targetId = link.getAttribute('href').substring(1);
    const targetSection = document.getElementById(targetId);
    if (targetSection) {
      // If accordion is closed, open it when clicked from TOC
      if(!targetSection.classList.contains('is-open')){
        targetSection.classList.add('is-open');
      }
      
      // Wait a tiny bit for the DOM to update the height before scrolling
      setTimeout(() => {
        const offset = 80;
        const elementPosition = targetSection.getBoundingClientRect().top;
        const offsetPosition = elementPosition + window.pageYOffset - offset;
        window.scrollTo({ top: offsetPosition, behavior: 'smooth' });
      }, 50);
      
      // On mobile, close TOC after clicking
      if(window.innerWidth <= 900) {
        toc.setAttribute('data-open', 'false');
      }
    }
  });
});

// Update progress bar
window.addEventListener('scroll', () => {
  const winScroll = document.body.scrollTop || document.documentElement.scrollTop;
  const height = document.documentElement.scrollHeight - document.documentElement.clientHeight;
  const scrolled = (winScroll / height) * 100;
  if(tocProgress) tocProgress.style.width = scrolled + '%';
});

// Back to top
const backTopBtn = document.getElementById('tocBackTop');
if(backTopBtn) {
  backTopBtn.addEventListener('click', () => {
    window.scrollTo({ top: 0, behavior: 'smooth' });
  });
}
</script>
</body>
</html>
