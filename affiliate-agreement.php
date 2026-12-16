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
<title>Affiliate Agreement — eliteali.com</title>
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
    <h1>Affiliate Agreement</h1>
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
<li><a href="#section-1" class="active"><span class="toc-num">01</span> <span class="toc-text">Definitions</span></a></li>
<li><a href="#section-2"><span class="toc-num">02</span> <span class="toc-text">Eligibility</span></a></li>
<li><a href="#section-3"><span class="toc-num">03</span> <span class="toc-text">Affiliate Responsibilities</span></a></li>
<li><a href="#section-4"><span class="toc-num">04</span> <span class="toc-text">Prohibited Activities</span></a></li>
<li><a href="#section-5"><span class="toc-num">05</span> <span class="toc-text">Traffic Quality Requirements</span></a></li>
<li><a href="#section-6"><span class="toc-num">06</span> <span class="toc-text">Fraud Detection And Monitoring</span></a></li>
<li><a href="#section-7"><span class="toc-num">07</span> <span class="toc-text">Commissions</span></a></li>
<li><a href="#section-8"><span class="toc-num">08</span> <span class="toc-text">Payment Terms</span></a></li>
<li><a href="#section-9"><span class="toc-num">09</span> <span class="toc-text">Payment Holds</span></a></li>
<li><a href="#section-10"><span class="toc-num">10</span> <span class="toc-text">Tax Responsibilities</span></a></li>
<li><a href="#section-11"><span class="toc-num">11</span> <span class="toc-text">Intellectual Property</span></a></li>
<li><a href="#section-12"><span class="toc-num">12</span> <span class="toc-text">Confidentiality</span></a></li>
<li><a href="#section-13"><span class="toc-num">13</span> <span class="toc-text">Termination</span></a></li>
<li><a href="#section-14"><span class="toc-num">14</span> <span class="toc-text">Limitation Of Liability</span></a></li>
<li><a href="#section-15"><span class="toc-num">15</span> <span class="toc-text">Indemnification</span></a></li>
<li><a href="#section-16"><span class="toc-num">16</span> <span class="toc-text">Disclaimers</span></a></li>
<li><a href="#section-17"><span class="toc-num">17</span> <span class="toc-text">Governing Law</span></a></li>
<li><a href="#section-18"><span class="toc-num">18</span> <span class="toc-text">Amendments</span></a></li>
<li><a href="#section-19"><span class="toc-num">19</span> <span class="toc-text">Contact Information</span></a></li>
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
  This Affiliate Agreement ("Agreement") is entered into between <strong>eliteali.com Limited</strong> ("Company," "eliteali.com," "we," "our," or "us") and the individual or entity applying to participate in the eliteali.com Affiliate Network ("Affiliate," "you," or "your").
  <br><br>
  By registering for, accessing, or participating in the eliteali.com Affiliate Network, you agree to be bound by the terms of this Agreement.
</div>

<section class="tos-section is-open" id="section-1">
  <div class="accordion-header">
    <span class="section-number">01</span>
    <h2>Definitions</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p><strong>Affiliate Account</strong> means the account created by an Affiliate within the eliteali.com platform.

<strong>Advertiser</strong> means a merchant, advertiser, agency, or business utilizing the eliteali.com platform to promote offers.

<strong>Campaign</strong> means any offer, advertisement, promotion, or marketing program available through the eliteali.com network.

<strong>Conversion</strong> means a valid user action defined by an advertiser, including but not limited to sales, registrations, leads, subscriptions, downloads, or other approved actions.

<strong>Fraudulent Activity</strong> means any activity that artificially inflates clicks, leads, conversions, commissions, or otherwise violates this Agreement.

<strong>Network</strong> means the eliteali.com affiliate marketing platform.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-2">
  <div class="accordion-header">
    <span class="section-number">02</span>
    <h2>Eligibility</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>To participate in the Network, you represent and warrant that:

<ul class="tos-list">
<li>You are at least 18 years old.</li>
<li>You have the legal authority to enter into this Agreement.</li>
<li>All information provided during registration is accurate and complete.</li>
<li>You will maintain accurate account information at all times.</li>
</ul>

eliteali.com reserves the right to approve or reject any application at its sole discretion.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-3">
  <div class="accordion-header">
    <span class="section-number">03</span>
    <h2>Affiliate Responsibilities</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>Affiliates agree to:

<ul class="tos-list">
<li>Promote campaigns ethically and lawfully.</li>
<li>Comply with all applicable local, national, and international laws.</li>
<li>Comply with advertiser-specific campaign requirements.</li>
<li>Maintain truthful and accurate advertising practices.</li>
<li>Ensure all traffic sources are disclosed upon request.</li>
</ul>

Affiliates are solely responsible for all content, websites, advertisements, and promotional methods used to generate traffic.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-4">
  <div class="accordion-header">
    <span class="section-number">04</span>
    <h2>Prohibited Activities</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>Affiliates shall not engage in any of the following activities:

<h3>Fraudulent Traffic</h3>

Including but not limited to:

<ul class="tos-list">
<li>Fake leads</li>
<li>Fake registrations</li>
<li>Fake purchases</li>
<li>Incentivized traffic where prohibited</li>
<li>Automated traffic</li>
<li>Bot traffic</li>
<li>Click farms</li>
<li>Proxy traffic</li>
<li>VPN-generated traffic</li>
<li>Device emulation</li>
<li>Conversion manipulation</li>
</ul>

<h3>Misleading Advertising</h3>

Affiliates shall not:

<ul class="tos-list">
<li>Use deceptive claims.</li>
<li>Make false promises.</li>
<li>Misrepresent products or services.</li>
<li>Create fake testimonials.</li>
<li>Use fake countdown timers or scarcity tactics.</li>
</ul>

<h3>Brand Violations</h3>

Affiliates shall not:

<ul class="tos-list">
<li>Register domains containing advertiser trademarks.</li>
<li>Impersonate advertisers.</li>
<li>Create unauthorized social media profiles.</li>
<li>Bid on restricted trademark terms where prohibited.</li>
</ul>

<h3>Spam</h3>

Affiliates shall not engage in:

<ul class="tos-list">
<li>Unsolicited email marketing.</li>
<li>SMS spam.</li>
<li>Forum spam.</li>
<li>Comment spam.</li>
<li>Automated messaging.</p></li>
</ul>
  \n  </div>
</section>

<section class="tos-section" id="section-5">
  <div class="accordion-header">
    <span class="section-number">05</span>
    <h2>Traffic Quality Requirements</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>All traffic must be:

<ul class="tos-list">
<li>Genuine</li>
<li>Verifiable</li>
<li>Human-generated</li>
<li>Compliant with advertiser requirements</li>
</ul>

eliteali.com reserves the right to audit traffic sources at any time.

Affiliates must provide traffic source information upon request.

Failure to provide requested information may result in account suspension.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-6">
  <div class="accordion-header">
    <span class="section-number">06</span>
    <h2>Fraud Detection And Monitoring</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>eliteali.com maintains fraud detection systems designed to identify:

<ul class="tos-list">
<li>Invalid clicks</li>
<li>Duplicate leads</li>
<li>Proxy usage</li>
<li>VPN usage</li>
<li>Bot traffic</li>
<li>Device manipulation</li>
<li>Suspicious conversion patterns</li>
</ul>

If fraudulent activity is detected, eliteali.com may:

<ul class="tos-list">
<li>Reverse conversions</li>
<li>Withhold commissions</li>
<li>Suspend campaigns</li>
<li>Suspend accounts</li>
<li>Terminate accounts</li>
<li>Report violations to advertisers</li>
</ul>

eliteali.com's determination regarding traffic quality shall be final.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-7">
  <div class="accordion-header">
    <span class="section-number">07</span>
    <h2>Commissions</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>Affiliates shall earn commissions only for valid conversions approved by both eliteali.com and the advertiser.

Commission amounts may vary by campaign.

eliteali.com reserves the right to:

<ul class="tos-list">
<li>Adjust commission rates.</li>
<li>Reverse invalid conversions.</li>
<li>Correct reporting errors.</li>
<li>Modify campaign payouts.</li>
</ul>

No commission is earned until the conversion has been validated.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-8">
  <div class="accordion-header">
    <span class="section-number">08</span>
    <h2>Payment Terms</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>Payments are subject to:

<ul class="tos-list">
<li>Minimum payment threshold requirements.</li>
<li>Advertiser approval.</li>
<li>Fraud review procedures.</li>
</ul>

Payments may be made via:

<ul class="tos-list">
<li>Bank Transfer</li>
<li>PayPal</li>
<li>Payoneer</li>
<li>Cryptocurrency</li>
<li>Other supported payment methods</li>
</ul>

eliteali.com reserves the right to delay payments pending fraud investigations or advertiser payment confirmation.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-9">
  <div class="accordion-header">
    <span class="section-number">09</span>
    <h2>Payment Holds</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>Payments may be placed on hold if:

<ul class="tos-list">
<li>Fraud is suspected.</li>
<li>Traffic quality concerns arise.</li>
<li>Identity verification is incomplete.</li>
<li>Chargebacks occur.</li>
<li>Advertisers dispute conversions.</li>
</ul>

During investigations, payments may be temporarily withheld until review is completed.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-10">
  <div class="accordion-header">
    <span class="section-number">10</span>
    <h2>Tax Responsibilities</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>Affiliates are solely responsible for:

<ul class="tos-list">
<li>Income taxes</li>
<li>VAT obligations</li>
<li>GST obligations</li>
<li>Withholding tax requirements</li>
<li>Other applicable tax obligations</li>
</ul>

eliteali.com does not provide tax advice.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-11">
  <div class="accordion-header">
    <span class="section-number">11</span>
    <h2>Intellectual Property</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>All trademarks, logos, platform content, software, and intellectual property remain the exclusive property of eliteali.com or its licensors.

Nothing in this Agreement grants ownership rights to Affiliates.

Affiliates may only use approved promotional materials provided by eliteali.com or advertisers.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-12">
  <div class="accordion-header">
    <span class="section-number">12</span>
    <h2>Confidentiality</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>Affiliates agree to keep confidential:

<ul class="tos-list">
<li>Campaign information</li>
<li>Payout information</li>
<li>Advertiser details</li>
<li>Internal communications</li>
<li>Technical systems</li>
<li>Business processes</li>
</ul>

Confidential information shall not be disclosed without prior written consent.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-13">
  <div class="accordion-header">
    <span class="section-number">13</span>
    <h2>Termination</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>Either party may terminate this Agreement at any time.

eliteali.com may immediately suspend or terminate an account for:

<ul class="tos-list">
<li>Fraudulent activity</li>
<li>Breach of this Agreement</li>
<li>Advertiser complaints</li>
<li>Compliance violations</li>
<li>Inactivity</li>
</ul>

Upon termination:

<ul class="tos-list">
<li>Affiliate access may be revoked.</li>
<li>Pending commissions may be withheld if violations occurred.</li>
<li>Fraudulent commissions shall be forfeited.</p></li>
</ul>
  \n  </div>
</section>

<section class="tos-section" id="section-14">
  <div class="accordion-header">
    <span class="section-number">14</span>
    <h2>Limitation Of Liability</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>To the fullest extent permitted by law:

eliteali.com shall not be liable for:

<ul class="tos-list">
<li>Indirect damages</li>
<li>Consequential damages</li>
<li>Lost profits</li>
<li>Business interruption</li>
<li>Data loss</li>
<li>Reputation damage</li>
</ul>

The total liability of eliteali.com shall not exceed the commissions paid to the Affiliate during the six (6) months preceding the event giving rise to the claim.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-15">
  <div class="accordion-header">
    <span class="section-number">15</span>
    <h2>Indemnification</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>Affiliates agree to indemnify and hold harmless eliteali.com, its directors, officers, employees, partners, and advertisers from any claims, damages, liabilities, costs, or expenses arising from:

<ul class="tos-list">
<li>Affiliate conduct</li>
<li>Violation of this Agreement</li>
<li>Violation of laws or regulations</li>
<li>Intellectual property infringement</li>
<li>Fraudulent activities</p></li>
</ul>
  \n  </div>
</section>

<section class="tos-section" id="section-16">
  <div class="accordion-header">
    <span class="section-number">16</span>
    <h2>Disclaimers</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>The Network and all services are provided on an <strong>"AS IS"</strong> and <strong>"AS AVAILABLE"</strong> basis.

eliteali.com makes no guarantees regarding:

<ul class="tos-list">
<li>Earnings</li>
<li>Campaign availability</li>
<li>Platform uptime</li>
<li>Conversion rates</li>
<li>Advertiser participation</p></li>
</ul>
  \n  </div>
</section>

<section class="tos-section" id="section-17">
  <div class="accordion-header">
    <span class="section-number">17</span>
    <h2>Governing Law</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>For users located in the United Kingdom, this Agreement shall be governed by the laws of <strong>England and Wales</strong>.

For users located in the United States, this Agreement shall be governed by the laws of the <strong>State of Delaware</strong>, without regard to conflict of law principles.

Any disputes shall be resolved through binding arbitration or the courts having proper jurisdiction, as determined by eliteali.com.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-18">
  <div class="accordion-header">
    <span class="section-number">18</span>
    <h2>Amendments</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p>eliteali.com may modify this Agreement at any time.

Updated versions shall be posted on the website.

Continued participation in the Network constitutes acceptance of any modifications.</p>
  \n  </div>
</section>

<section class="tos-section" id="section-19">
  <div class="accordion-header">
    <span class="section-number">19</span>
    <h2>Contact Information</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">\n
    <p><strong>eliteali.com Limited</strong>
Support Email: <a href="mailto:support@eliteali.com" style="color:var(--p)">support@eliteali.com</a>
Website: eliteali.com

By creating an Affiliate Account or participating in any campaign within the eliteali.com Network, you acknowledge that you have read, understood, and agree to be bound by this Affiliate Agreement.</p>
  \n  </div>
</section>

</main>
</div>

<!-- ── FOOTER ── -->
<footer>
  <div class="footer-bottom" style="display:flex;flex-direction:column;align-items:center;gap:12px;text-align:center">
    <ul class="footer-links-row" style="display:flex;gap:16px 20px;list-style:none;flex-wrap:wrap;justify-content:center">
      <li><a href="/">Home</a></li>
      <li><a href="/terms-of-service">Terms of Service</a></li>
      <li><a href="/privacy-policy">Privacy Policy</a></li>
      <li><a href="/affiliate-agreement" class="active-link">Affiliate Agreement</a></li>
      <li><a href="/anti-fraud-policy">Anti-Fraud Policy</a></li>
      <li><a href="/gdpr-compliance-policy">GDPR Compliance</a></li>
      <li><a href="/refund-payment-policy">Refund Policy</a></li>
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
