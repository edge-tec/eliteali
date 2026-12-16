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
<title>GDPR Compliance Policy — eliteali.com</title>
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
    <h1>GDPR Compliance Policy</h1>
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
<li><a href="#section-1" class="active"><span class="toc-num">01</span> <span class="toc-text">Data Controller</span></a></li>
<li><a href="#section-2"><span class="toc-num">02</span> <span class="toc-text">Our Commitment To Data Protection</span></a></li>
<li><a href="#section-3"><span class="toc-num">03</span> <span class="toc-text">Personal Data We Collect</span></a></li>
<li><a href="#section-4"><span class="toc-num">04</span> <span class="toc-text">Legal Basis For Processing</span></a></li>
<li><a href="#section-5"><span class="toc-num">05</span> <span class="toc-text">How We Use Personal Data</span></a></li>
<li><a href="#section-6"><span class="toc-num">06</span> <span class="toc-text">Cookies And Tracking Technologies</span></a></li>
<li><a href="#section-7"><span class="toc-num">07</span> <span class="toc-text">Data Sharing And Disclosure</span></a></li>
<li><a href="#section-8"><span class="toc-num">08</span> <span class="toc-text">International Data Transfers</span></a></li>
<li><a href="#section-9"><span class="toc-num">09</span> <span class="toc-text">Data Retention</span></a></li>
<li><a href="#section-10"><span class="toc-num">10</span> <span class="toc-text">Data Security</span></a></li>
<li><a href="#section-11"><span class="toc-num">11</span> <span class="toc-text">Data Subject Rights</span></a></li>
<li><a href="#section-12"><span class="toc-num">12</span> <span class="toc-text">Data Subject Requests</span></a></li>
<li><a href="#section-13"><span class="toc-num">13</span> <span class="toc-text">Automated Decision-Making And Profiling</span></a></li>
<li><a href="#section-14"><span class="toc-num">14</span> <span class="toc-text">Children'S Privacy</span></a></li>
<li><a href="#section-15"><span class="toc-num">15</span> <span class="toc-text">Data Breach Procedures</span></a></li>
<li><a href="#section-16"><span class="toc-num">16</span> <span class="toc-text">Third-Party Websites</span></a></li>
<li><a href="#section-17"><span class="toc-num">17</span> <span class="toc-text">Changes To This Policy</span></a></li>
<li><a href="#section-18"><span class="toc-num">18</span> <span class="toc-text">Contact Information</span></a></li>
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
  This GDPR Compliance Policy ("Policy") explains how eliteali.com Limited ("eliteali.com," "Company," "we," "our," or "us") collects, processes, stores, protects, and transfers personal data in accordance with the <strong>UK General Data Protection Regulation (UK GDPR)</strong>, the <strong>EU General Data Protection Regulation (EU GDPR)</strong>, the <strong>Data Protection Act 2018</strong>, and other applicable privacy laws.
  <br><br>
  This Policy applies to all visitors, affiliates, advertisers, publishers, customers, business partners, and users of the eliteali.com platform and services.
</div>

<section class="tos-section is-open" id="section-1">
  <div class="accordion-header">
    <span class="section-number">01</span>
    <h2>Data Controller</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>For the purposes of applicable data protection laws, eliteali.com Limited acts as the Data Controller for personal data collected through the eliteali.com website and services.

<strong>Data Controller</strong>

eliteali.com Limited
Website: eliteali.com
Email: <a href="mailto:privacy@eliteali.com" style="color:var(--p)">privacy@eliteali.com</a></p>
  </div>
</section>

<section class="tos-section" id="section-2">
  <div class="accordion-header">
    <span class="section-number">02</span>
    <h2>Our Commitment To Data Protection</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com is committed to:

<ul class="tos-list">
<li>Processing personal data lawfully, fairly, and transparently.</li>
<li>Collecting only the data necessary for legitimate business purposes.</li>
<li>Protecting personal data through appropriate technical and organizational measures.</li>
<li>Respecting the rights of data subjects.</li>
<li>Maintaining compliance with applicable privacy and data protection laws.</p></li>
</ul>
  </div>
</section>

<section class="tos-section" id="section-3">
  <div class="accordion-header">
    <span class="section-number">03</span>
    <h2>Personal Data We Collect</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>We may collect the following categories of personal data:

<h3>Identity Information</h3>

<ul class="tos-list">
<li>Full name</li>
<li>Date of birth (where required)</li>
<li>Government-issued identification documents (for verification purposes)</li>
</ul>

<h3>Contact Information</h3>

<ul class="tos-list">
<li>Email address</li>
<li>Telephone number</li>
<li>Business contact details</li>
<li>Mailing address</li>
</ul>

<h3>Account Information</h3>

<ul class="tos-list">
<li>Username</li>
<li>Password (encrypted)</li>
<li>Account preferences</li>
<li>Communication preferences</li>
</ul>

<h3>Financial Information</h3>

<ul class="tos-list">
<li>Bank account information</li>
<li>Payment processor details</li>
<li>Tax identification numbers</li>
<li>VAT numbers</li>
</ul>

<h3>Technical Information</h3>

<ul class="tos-list">
<li>IP address</li>
<li>Device identifiers</li>
<li>Browser information</li>
<li>Operating system</li>
<li>Referral information</li>
<li>Cookies and tracking data</li>
</ul>

<h3>Marketing and Traffic Information</h3>

<ul class="tos-list">
<li>Traffic source data</li>
<li>Conversion data</li>
<li>Campaign activity</li>
<li>Affiliate performance metrics</p></li>
</ul>
  </div>
</section>

<section class="tos-section" id="section-4">
  <div class="accordion-header">
    <span class="section-number">04</span>
    <h2>Legal Basis For Processing</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>We process personal data under one or more of the following lawful bases:

<h3>Contractual Necessity</h3>

Processing required to:

<ul class="tos-list">
<li>Create user accounts</li>
<li>Manage affiliate relationships</li>
<li>Process commissions</li>
<li>Provide platform services</li>
</ul>

<h3>Legitimate Interests</h3>

Processing necessary to:

<ul class="tos-list">
<li>Prevent fraud</li>
<li>Maintain network security</li>
<li>Improve platform performance</li>
<li>Analyze traffic quality</li>
<li>Conduct business operations</li>
</ul>

<h3>Legal Obligations</h3>

Processing required to:

<ul class="tos-list">
<li>Comply with tax laws</li>
<li>Meet regulatory requirements</li>
<li>Respond to lawful requests from authorities</li>
</ul>

<h3>Consent</h3>

Where required by law, we rely on consent for:

<ul class="tos-list">
<li>Marketing communications</li>
<li>Certain cookie technologies</li>
<li>Optional data processing activities</li>
</ul>

Users may withdraw consent at any time.</p>
  </div>
</section>

<section class="tos-section" id="section-5">
  <div class="accordion-header">
    <span class="section-number">05</span>
    <h2>How We Use Personal Data</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>We use personal data to:

<ul class="tos-list">
<li>Operate and manage the eliteali.com platform.</li>
<li>Verify user identities.</li>
<li>Process affiliate commissions and payments.</li>
<li>Detect and prevent fraud.</li>
<li>Monitor compliance with network policies.</li>
<li>Provide customer support.</li>
<li>Improve services and user experience.</li>
<li>Fulfill contractual obligations.</li>
<li>Comply with legal and regulatory requirements.</p></li>
</ul>
  </div>
</section>

<section class="tos-section" id="section-6">
  <div class="accordion-header">
    <span class="section-number">06</span>
    <h2>Cookies And Tracking Technologies</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com uses cookies, pixels, and similar technologies to:

<ul class="tos-list">
<li>Authenticate users.</li>
<li>Track affiliate referrals.</li>
<li>Measure campaign performance.</li>
<li>Analyze website traffic.</li>
<li>Enhance security.</li>
<li>Improve user experience.</li>
</ul>

Users may manage cookie preferences through browser settings or our Cookie Consent Banner where applicable.</p>
  </div>
</section>

<section class="tos-section" id="section-7">
  <div class="accordion-header">
    <span class="section-number">07</span>
    <h2>Data Sharing And Disclosure</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>We do not sell personal data.

We may share personal data with:

<h3>Service Providers</h3>

<ul class="tos-list">
<li>Payment processors</li>
<li>Hosting providers</li>
<li>Cloud infrastructure providers</li>
<li>Analytics providers</li>
<li>Fraud detection services</li>
</ul>

<h3>Business Partners</h3>

<ul class="tos-list">
<li>Advertisers</li>
<li>Agencies</li>
<li>Affiliate partners</li>
</ul>

<h3>Legal Authorities</h3>

Where required by:

<ul class="tos-list">
<li>Court orders</li>
<li>Regulatory investigations</li>
<li>Legal obligations</li>
</ul>

All third-party recipients are required to maintain appropriate safeguards for personal data.</p>
  </div>
</section>

<section class="tos-section" id="section-8">
  <div class="accordion-header">
    <span class="section-number">08</span>
    <h2>International Data Transfers</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Personal data may be transferred outside the United Kingdom or European Economic Area (EEA).

Where such transfers occur, eliteali.com will implement appropriate safeguards, including:

<ul class="tos-list">
<li>Standard Contractual Clauses (SCCs)</li>
<li>UK International Data Transfer Agreements (IDTAs)</li>
<li>Adequacy Decisions issued by relevant authorities</li>
<li>Other lawful transfer mechanisms</p></li>
</ul>
  </div>
</section>

<section class="tos-section" id="section-9">
  <div class="accordion-header">
    <span class="section-number">09</span>
    <h2>Data Retention</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Personal data will be retained only for as long as necessary to:

<ul class="tos-list">
<li>Fulfill contractual obligations</li>
<li>Process transactions</li>
<li>Resolve disputes</li>
<li>Comply with legal requirements</li>
<li>Prevent fraud</li>
</ul>

Retention periods may vary depending on the nature of the information and applicable legal requirements.

Upon expiration of retention periods, personal data will be securely deleted or anonymized.</p>
  </div>
</section>

<section class="tos-section" id="section-10">
  <div class="accordion-header">
    <span class="section-number">10</span>
    <h2>Data Security</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com implements appropriate technical and organizational measures to protect personal data, including:

<ul class="tos-list">
<li>SSL/TLS encryption</li>
<li>Secure server infrastructure</li>
<li>Access controls</li>
<li>Multi-factor authentication where applicable</li>
<li>Data minimization practices</li>
<li>Fraud monitoring systems</li>
<li>Security auditing and monitoring</li>
</ul>

Despite our efforts, no system can guarantee absolute security.</p>
  </div>
</section>

<section class="tos-section" id="section-11">
  <div class="accordion-header">
    <span class="section-number">11</span>
    <h2>Data Subject Rights</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Under applicable GDPR legislation, individuals may have the following rights:

<h3>Right of Access</h3>

Request access to personal data held by eliteali.com.

<h3>Right to Rectification</h3>

Request correction of inaccurate or incomplete information.

<h3>Right to Erasure</h3>

Request deletion of personal data under certain circumstances.

<h3>Right to Restrict Processing</h3>

Request limitation of data processing activities.

<h3>Right to Data Portability</h3>

Receive personal data in a structured, machine-readable format.

<h3>Right to Object</h3>

Object to processing based on legitimate interests or direct marketing.

<h3>Right to Withdraw Consent</h3>

Withdraw consent at any time where processing is based on consent.

<h3>Right to Lodge a Complaint</h3>

Submit complaints to the relevant data protection authority.</p>
  </div>
</section>

<section class="tos-section" id="section-12">
  <div class="accordion-header">
    <span class="section-number">12</span>
    <h2>Data Subject Requests</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Requests relating to privacy rights may be submitted to:

<strong>Email:</strong> <a href="mailto:privacy@eliteali.com" style="color:var(--p)">privacy@eliteali.com</a>

eliteali.com will respond within the timeframes required by applicable law, typically within one month of receiving a valid request.

We may request identity verification before fulfilling requests.</p>
  </div>
</section>

<section class="tos-section" id="section-13">
  <div class="accordion-header">
    <span class="section-number">13</span>
    <h2>Automated Decision-Making And Profiling</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com may use automated systems to:

<ul class="tos-list">
<li>Detect fraud</li>
<li>Evaluate traffic quality</li>
<li>Identify suspicious activity</li>
<li>Monitor compliance</li>
</ul>

Such systems are designed to protect the integrity of the platform and are subject to human review where appropriate.</p>
  </div>
</section>

<section class="tos-section" id="section-14">
  <div class="accordion-header">
    <span class="section-number">14</span>
    <h2>Children'S Privacy</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com services are not intended for individuals under the age of 18.

We do not knowingly collect personal data from children.

If we become aware that personal data from a child has been collected, we will take reasonable steps to delete such information.</p>
  </div>
</section>

<section class="tos-section" id="section-15">
  <div class="accordion-header">
    <span class="section-number">15</span>
    <h2>Data Breach Procedures</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>In the event of a personal data breach, eliteali.com will:

<ul class="tos-list">
<li>Investigate the incident promptly.</li>
<li>Mitigate potential risks.</li>
<li>Notify relevant authorities where legally required.</li>
<li>Notify affected individuals when required by applicable law.</p></li>
</ul>
  </div>
</section>

<section class="tos-section" id="section-16">
  <div class="accordion-header">
    <span class="section-number">16</span>
    <h2>Third-Party Websites</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>Our platform may contain links to third-party websites.

eliteali.com is not responsible for the privacy practices or content of third-party services.

Users should review the privacy policies of any third-party websites they visit.</p>
  </div>
</section>

<section class="tos-section" id="section-17">
  <div class="accordion-header">
    <span class="section-number">17</span>
    <h2>Changes To This Policy</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <p>eliteali.com may amend this GDPR Compliance Policy from time to time.

Any updates will be published on the website with a revised effective date.

Continued use of the platform after publication constitutes acceptance of the updated Policy.</p>
  </div>
</section>

<section class="tos-section" id="section-18">
  <div class="accordion-header">
    <span class="section-number">18</span>
    <h2>Contact Information</h2>
    <svg class="accordion-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
  </div>
  <div class="accordion-content">
    <h3>Privacy and Data Protection Officer</h3>

<strong>eliteali.com Limited</strong>
Website: eliteali.com
Email: <a href="mailto:privacy@eliteali.com" style="color:var(--p)">privacy@eliteali.com</a>

For all privacy, GDPR, data access, correction, deletion, portability, or compliance-related inquiries, please contact the Privacy Department using the details above.
  </div>
</section>

<div class="notice-block" style="margin-top:24px;">
  <strong>By using eliteali.com, registering an account, submitting personal information, or participating in the eliteali.com Network, you acknowledge that you have read and understood this GDPR Compliance Policy and consent to the processing of your personal data as described herein, where consent is the lawful basis for processing.</strong>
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
      <li><a href="/gdpr-compliance-policy" class="active-link">GDPR Compliance</a></li>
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
