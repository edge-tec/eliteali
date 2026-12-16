<?php
function parseFooterLinks(string $raw): array {
    $links = [];
    foreach (explode("\n", $raw) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = explode('|', $line, 2);
        $links[] = ['label' => trim($parts[0]), 'url' => isset($parts[1]) ? trim($parts[1]) : '#'];
    }
    return $links;
}

if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/core/functions.php';
    $siteName      = setting('site_name', 'Mailszo');
    $siteUrl       = defined('SITE_URL') ? SITE_URL : '';
    $logoPath      = setting('logo_path', '');
    $loginLogoPath = setting('login_logo_path', '');
    $faviconPath   = setting('favicon_path', '/assets/img/favicon.png?v=20261206');
    $landingTerms  = setting('landing_terms', setting('terms_and_conditions', ''));
    $landingPrivacy = setting('landing_privacy', '');

    $footerDesc        = setting('footer_desc', 'Global performance & affiliate marketing platform connecting vetted publishers with leading advertisers worldwide.');
    $footerCopyright   = setting('footer_copyright', 'All Rights Reserved. | ' . strtolower($siteName) . ' Performance Affiliate Network');
    $footerPoweredBy   = setting('footer_powered_by', '');
    $footerSocialTg    = setting('footer_social_telegram', '') ?: 'https://t.me/contotis';
    if ($footerSocialTg === '#') $footerSocialTg = 'https://t.me/contotis';
    $footerSocialLi    = setting('footer_social_linkedin', '#');
    $footerSocialTw    = setting('footer_social_twitter', '#');
    $footerSocialFb    = setting('footer_social_facebook', '#');
    $siteSlug          = strtolower(str_replace(' ', '', $siteName));
    $footerEmail       = setting('footer_contact_email') ?: 'support@' . (strpos($siteSlug, '.') !== false ? $siteSlug : $siteSlug . '.com');
    $footerTelegram    = setting('footer_contact_telegram') ?: '@contotis';
    $footerLocation    = setting('footer_contact_location', 'London, England');
} else {
    $siteName = 'Mailszo'; $siteUrl = ''; $logoPath = ''; $loginLogoPath = '';
    $faviconPath = ''; $landingTerms = ''; $landingPrivacy = '';
    $footerDesc = 'Global performance & affiliate marketing platform connecting vetted publishers with leading advertisers worldwide.';
    $footerCopyright = 'All Rights Reserved. | mailszo.com Performance Affiliate Network';
    $footerPoweredBy = '';
    $footerSocialTg = 'https://t.me/contotis'; $footerSocialLi = '#'; $footerSocialTw = '#'; $footerSocialFb = '#';
    $footerEmail = 'support@mailszo.com'; $footerTelegram = '@contotis'; $footerLocation = 'London, England';
}
$navLogo = $loginLogoPath ?: $logoPath;

function parseLandingCampaigns(string $raw): array {
    $camps = [];
    foreach (explode("\n", $raw) as $line) {
        $line = trim($line);
        if (!$line) continue;
        $parts = array_map('trim', explode('|', $line));
        $camps[] = [
            'name'   => $parts[0] ?? 'Campaign',
            'payout' => $parts[1] ?? '$0.00',
            'status' => strtolower($parts[2] ?? 'active') === 'pending' ? 'pending' : 'active',
        ];
    }
    return $camps;
}
$defaultCampaignsRaw = "Dating SOI — US | \$9.00 | active\nCasino CPA — EU | \$42.00 | active\nFinance CPL — UK | \$18.00 | pending";
$topCampaigns = parseLandingCampaigns(
    function_exists('setting') ? setting('landing_top_campaigns', $defaultCampaignsRaw) : $defaultCampaignsRaw
);

$marketplaceOffers = [
    [
        'id' => 'mz-101',
        'code' => 'DT',
        'color' => '#e11d48',
        'bg' => '#fff1f2',
        'name' => 'EliteMatch Direct SOI',
        'category' => 'Dating',
        'geo' => 'US, UK, CA, AU',
        'payout' => '$8.50',
        'type' => 'SOI Lead',
        'cr' => '9.4%',
        'desc' => 'High-converting mainstream dating funnel with localized landers, mobile-optimized signup, and uncapped Tier-1 volume.'
    ],
    [
        'id' => 'mz-102',
        'code' => 'SW',
        'color' => '#d97706',
        'bg' => '#fffbeb',
        'name' => 'PrimeRewards Gift Box',
        'category' => 'Sweepstakes',
        'geo' => 'US, DE, FR, NL',
        'payout' => '$4.20',
        'type' => 'SOI / DOI',
        'cr' => '14.2%',
        'desc' => 'Instant-win retail voucher sweepstakes built for push, native, and social traffic with fast single-opt-in conversion.'
    ],
    [
        'id' => 'mz-103',
        'code' => 'FN',
        'color' => '#2563eb',
        'bg' => '#eff6ff',
        'name' => 'NovaBank Smart Credit',
        'category' => 'Finance',
        'geo' => 'US, UK, EU',
        'payout' => '$65.00',
        'type' => 'CPA Approved',
        'cr' => '4.8%',
        'desc' => 'Direct digital banking and credit comparison offer with high approval rates, API lead delivery, and weekly payouts.'
    ],
    [
        'id' => 'mz-104',
        'code' => 'HL',
        'color' => '#059669',
        'bg' => '#ecfdf5',
        'name' => 'VitalCore Daily Wellness',
        'category' => 'Health',
        'geo' => 'US, CA, UK, DE',
        'payout' => '$48.00',
        'type' => 'COD / Sale',
        'cr' => '6.1%',
        'desc' => 'Clean-label supplement brand with pre-tested advertorials, high checkout conversion, and strong recurring rebill value.'
    ],
    [
        'id' => 'mz-105',
        'code' => 'GM',
        'color' => '#7c3aed',
        'bg' => '#f5f3ff',
        'name' => 'ApexArena Cloud Gaming',
        'category' => 'Gaming',
        'geo' => 'Worldwide (150+)',
        'payout' => '$24.00',
        'type' => 'CPA Deposit / Sub',
        'cr' => '5.6%',
        'desc' => 'Cross-platform gaming subscription with instant S2S attribution, custom esports creatives, and global GEO acceptance.'
    ],
    [
        'id' => 'mz-106',
        'code' => 'SW',
        'color' => '#0284c7',
        'bg' => '#f0f9ff',
        'name' => 'ShieldVPN Pro Suite',
        'category' => 'Software',
        'geo' => 'Global Tier 1–3',
        'payout' => '$38.00',
        'type' => 'Free Trial / CPA',
        'cr' => '7.3%',
        'desc' => 'Top-rated cybersecurity and privacy SaaS with 30-day attribution window, multi-device apps, and high EPC on search & content.'
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<?php if (class_exists('SeoManager')) SeoManager::renderHead($siteName . ' – Performance Affiliate Marketing Network', $footerDesc ?? '', '/'); else { ?>
<title><?= htmlspecialchars($siteName) ?> – Performance Affiliate Marketing Network</title>
<meta name="description" content="<?= htmlspecialchars($footerDesc) ?>">
<?php } ?>
<?php if ($faviconPath): ?>
<link rel="icon" href="<?= htmlspecialchars($faviconPath) ?>">
<?php else: ?>
<link rel="icon" type="image/png" href="/assets/img/favicon.png?v=20261206">
<link rel="apple-touch-icon" href="/assets/img/favicon.png?v=20261206">
<?php endif; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --navy:#0b132b;
  --navy-2:#14213d;
  --blue:#2563eb;
  --blue-dark:#1d4ed8;
  --blue-soft:#eff6ff;
  --violet:#6366f1;
  --violet-soft:#eef2ff;
  --emerald:#10b981;
  --emerald-dark:#059669;
  --emerald-soft:#ecfdf5;
  --amber:#f59e0b;
  --bg:#ffffff;
  --bg-subtle:#f8fafc;
  --bg-muted:#f1f5f9;
  --border:rgba(15,23,42,0.08);
  --border-strong:rgba(15,23,42,0.14);
  --text:#0f172a;
  --text-2:#334155;
  --muted:#64748b;
  --shadow-xs:0 1px 2px rgba(15,23,42,0.05);
  --shadow-sm:0 4px 14px -4px rgba(15,23,42,0.08), 0 1px 2px rgba(15,23,42,0.04);
  --shadow-md:0 16px 38px -14px rgba(15,23,42,0.12), 0 4px 12px -4px rgba(37,99,235,0.06);
  --shadow-lg:0 30px 64px -18px rgba(11,19,43,0.18), 0 10px 24px -8px rgba(37,99,235,0.10);
  --radius:16px;
}

html{scroll-behavior:smooth;color-scheme:light}
body{
  font-family:'Inter',system-ui,-apple-system,sans-serif;
  background:var(--bg);
  color:var(--text);
  line-height:1.6;
  overflow-x:hidden;
  -webkit-font-smoothing:antialiased;
}
h1,h2,h3,h4,.brand-text{font-family:'Plus Jakarta Sans','Inter',sans-serif}
a{text-decoration:none;color:inherit}
button{font-family:inherit}
img,svg{display:block;max-width:100%}

.container{width:100%;max-width:1220px;margin:0 auto;padding:0 20px}

/* ── STICKY NAVIGATION ── */
.navbar{
  position:sticky;top:0;z-index:1000;
  background:rgba(255,255,255,0.88);
  backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);
  border-bottom:1px solid var(--border);
  transition:box-shadow .25s ease, background-color .25s ease;
}
.navbar.scrolled{
  background:rgba(255,255,255,0.97);
  box-shadow:0 8px 28px -12px rgba(11,19,43,0.12);
}
.nav-inner{
  height:72px;display:flex;align-items:center;justify-content:space-between;gap:20px;
}
.brand{display:inline-flex;align-items:center;gap:10px;flex-shrink:0}
.brand-badge{
  width:34px;height:34px;border-radius:10px;
  background:linear-gradient(135deg,var(--navy) 0%,var(--blue) 65%,var(--violet) 100%);
  color:#fff;display:inline-flex;align-items:center;justify-content:center;
  font-family:'Plus Jakarta Sans',sans-serif;font-weight:800;font-size:16px;
  box-shadow:0 6px 14px -4px rgba(37,99,235,0.42);
}
.brand-text{font-size:20px;font-weight:800;letter-spacing:-0.03em;color:var(--navy)}
.nav-links{display:none;align-items:center;gap:4px;list-style:none}
.nav-links a{
  font-size:14px;font-weight:500;color:var(--text-2);
  padding:8px 12px;border-radius:9px;transition:color .2s, background-color .2s;
}
.nav-links a:hover{color:var(--blue);background:var(--blue-soft)}
.nav-cta{display:none;align-items:center;gap:10px;flex-shrink:0}

/* ── BUTTONS ── */
.btn{
  display:inline-flex;align-items:center;justify-content:center;gap:8px;
  padding:10px 18px;border-radius:10px;font-size:14px;font-weight:600;
  border:1px solid transparent;cursor:pointer;white-space:nowrap;
  transition:transform .2s cubic-bezier(.22,1,.36,1), box-shadow .2s ease, background-color .2s ease, border-color .2s ease, color .2s ease;
}
.btn-primary{
  background:linear-gradient(135deg,var(--blue) 0%,var(--violet) 100%);
  color:#fff;
  box-shadow:0 8px 20px -6px rgba(37,99,235,0.48), inset 0 1px 0 rgba(255,255,255,0.28);
}
.btn-primary:hover{
  transform:translateY(-2px);
  box-shadow:0 14px 28px -6px rgba(37,99,235,0.52), inset 0 1px 0 rgba(255,255,255,0.35);
}
.btn-secondary{
  background:#fff;color:var(--navy);border-color:var(--border-strong);
  box-shadow:var(--shadow-xs);
}
.btn-secondary:hover{
  transform:translateY(-2px);border-color:var(--blue);color:var(--blue);
  box-shadow:var(--shadow-sm);
}
.btn-ghost{background:transparent;color:var(--text-2)}
.btn-ghost:hover{color:var(--navy);background:var(--bg-muted)}
.btn-lg{padding:13px 24px;font-size:15px;border-radius:11px}
.btn-white{background:#fff;color:var(--navy);box-shadow:0 12px 24px -8px rgba(0,0,0,0.28)}
.btn-white:hover{transform:translateY(-2px);box-shadow:0 16px 32px -8px rgba(0,0,0,0.36)}
.btn-glass{background:rgba(255,255,255,0.12);color:#fff;border-color:rgba(255,255,255,0.28)}
.btn-glass:hover{background:rgba(255,255,255,0.20);transform:translateY(-2px)}

.menu-btn{
  display:inline-flex;flex-direction:column;gap:5px;
  background:#fff;border:1px solid var(--border-strong);border-radius:9px;padding:9px;cursor:pointer;
}
.menu-btn span{width:20px;height:2px;background:var(--navy);border-radius:2px}
.mobile-drawer{
  display:none;flex-direction:column;gap:8px;
  padding:14px 20px 20px;background:#fff;border-top:1px solid var(--border);
  box-shadow:0 16px 32px -12px rgba(11,19,43,0.14);
}
.navbar.open .mobile-drawer{display:flex}
.mobile-drawer a{padding:9px 12px;border-radius:9px;font-size:15px;font-weight:500;color:var(--text-2)}
.mobile-drawer a:hover{background:var(--blue-soft);color:var(--blue)}
.mobile-drawer-cta{display:flex;flex-direction:column;gap:8px;margin-top:8px;padding-top:12px;border-top:1px solid var(--border)}

/* ── HERO SECTION ── */
.hero{
  position:relative;overflow:hidden;
  padding:56px 0 72px;
  background:
    radial-gradient(ellipse 65% 55% at 88% 8%, rgba(37,99,235,0.09) 0%, transparent 68%),
    radial-gradient(ellipse 50% 45% at 8% 18%, rgba(99,102,241,0.07) 0%, transparent 65%),
    linear-gradient(180deg, #ffffff 0%, #f8fafc 100%);
  border-bottom:1px solid var(--border);
}
.hero-grid{display:grid;grid-template-columns:1fr;gap:44px;align-items:center}
.hero-pill{
  display:inline-flex;align-items:center;gap:8px;
  background:var(--blue-soft);border:1px solid rgba(37,99,235,0.18);
  color:var(--blue-dark);border-radius:999px;padding:5px 14px;
  font-size:12.5px;font-weight:600;margin-bottom:20px;
}
.hero-pill-dot{width:7px;height:7px;border-radius:50%;background:var(--emerald)}
.hero h1{
  font-size:clamp(34px,4.8vw,54px);font-weight:800;line-height:1.1;
  letter-spacing:-0.03em;color:var(--navy);margin-bottom:18px;
}
.hero h1 .accent{
  background:linear-gradient(135deg,var(--blue) 0%,var(--violet) 100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
}
.hero-sub{
  font-size:16.5px;color:var(--muted);line-height:1.72;
  max-width:540px;margin-bottom:28px;
}
.hero-btns{display:flex;flex-wrap:wrap;gap:12px;margin-bottom:28px}
.hero-trust{
  display:flex;flex-wrap:wrap;align-items:center;gap:18px;
  font-size:13px;color:var(--muted);font-weight:500;
}
.hero-trust span{display:inline-flex;align-items:center;gap:6px}
.hero-trust svg{color:var(--emerald);flex-shrink:0}

/* Hero 3D Dashboard Visualization */
.hero-visual{position:relative;perspective:1400px}
.hero-dash{
  --rx:4deg;--ry:-5deg;
  transform-style:preserve-3d;
  transform:rotateX(var(--rx)) rotateY(var(--ry));
  transition:transform .28s cubic-bezier(.22,1,.36,1);
  background:rgba(255,255,255,0.94);
  backdrop-filter:blur(14px);
  border:1px solid rgba(15,23,42,0.10);
  border-radius:20px;padding:20px;
  box-shadow:var(--shadow-lg);
  position:relative;
}
.hd-top{
  display:flex;align-items:center;justify-content:space-between;
  padding-bottom:12px;margin-bottom:14px;border-bottom:1px solid var(--border);
}
.hd-dots{display:flex;align-items:center;gap:6px}
.hd-dots i{width:9px;height:9px;border-radius:50%;display:block}
.hd-label{font-size:12px;font-weight:600;color:var(--muted);margin-left:6px}
.hd-live{
  font-size:11px;font-weight:700;color:var(--emerald-dark);
  background:var(--emerald-soft);padding:3px 9px;border-radius:999px;
}
.hd-metrics{display:grid;grid-template-columns:repeat(2,1fr);gap:10px;margin-bottom:14px}
.hd-m{
  background:var(--bg-subtle);border:1px solid var(--border);border-radius:12px;padding:11px 12px;
}
.hd-m-lbl{font-size:10.5px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.hd-m-val{font-family:'Plus Jakarta Sans',sans-serif;font-size:18px;font-weight:800;color:var(--navy);margin-top:2px}
.hd-m-chg{font-size:11px;font-weight:600;color:var(--emerald-dark)}
.hd-chart{
  background:var(--bg-subtle);border:1px solid var(--border);border-radius:13px;
  padding:12px 14px;margin-bottom:14px;
}
.hd-chart-head{display:flex;justify-content:space-between;align-items:center;font-size:11.5px;font-weight:600;color:var(--text-2);margin-bottom:8px}
.hd-chart-head strong{color:var(--blue)}
.hd-activity{display:flex;flex-direction:column;gap:7px}
.hd-act-title{font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.05em}
.hd-act-row{
  display:flex;align-items:center;justify-content:space-between;gap:8px;
  background:#fff;border:1px solid var(--border);border-radius:10px;padding:8px 11px;font-size:12px;
}
.hd-act-left{display:flex;align-items:center;gap:8px;font-weight:600;color:var(--text-2)}
.hd-act-dot{width:7px;height:7px;border-radius:50%;background:var(--emerald)}
.hd-act-val{font-weight:700;color:var(--navy)}

.float-widget{
  display:none;position:absolute;
  background:rgba(255,255,255,0.96);backdrop-filter:blur(12px);
  border:1px solid rgba(15,23,42,0.09);border-radius:14px;padding:11px 14px;
  box-shadow:0 20px 40px -12px rgba(11,19,43,0.18);
  align-items:center;gap:10px;transform:translateZ(42px);
}
.fw-top{top:-18px;right:-16px}
.fw-bottom{bottom:-18px;left:-20px}
.fw-ico{
  width:36px;height:36px;border-radius:10px;display:flex;align-items:center;justify-content:center;
  color:#fff;font-weight:800;font-size:14px;flex-shrink:0;
}
.fw-ico.blue{background:linear-gradient(135deg,var(--blue),var(--violet))}
.fw-ico.green{background:linear-gradient(135deg,var(--emerald),var(--emerald-dark))}
.fw-l{font-size:10px;font-weight:700;text-transform:uppercase;color:var(--muted);letter-spacing:.04em}
.fw-v{font-family:'Plus Jakarta Sans',sans-serif;font-size:14.5px;font-weight:800;color:var(--navy)}

/* ── TRUSTED STATS ── */
.stats-section{background:#fff;padding:44px 0;border-bottom:1px solid var(--border)}
.stats-grid{display:grid;grid-template-columns:repeat(2,1fr);gap:16px}
.stat-box{
  background:var(--bg-subtle);border:1px solid var(--border);border-radius:16px;
  padding:24px 18px;text-align:center;transition:transform .2s ease, box-shadow .2s ease;
}
.stat-box:hover{transform:translateY(-3px);box-shadow:var(--shadow-sm)}
.stat-num{
  display:block;font-family:'Plus Jakarta Sans',sans-serif;
  font-size:clamp(28px,3.2vw,38px);font-weight:800;line-height:1.1;
  background:linear-gradient(135deg,var(--navy) 0%,var(--blue) 70%,var(--violet) 100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
}
.stat-lbl{font-size:13.5px;font-weight:600;color:var(--muted);margin-top:6px;display:block}

/* ── COMMON SECTIONS ── */
.section{padding:76px 0}
.section-subtle{background:var(--bg-subtle);border-top:1px solid var(--border);border-bottom:1px solid var(--border)}
.sec-head{max-width:650px;margin-bottom:44px}
.sec-head.center{text-align:center;margin-left:auto;margin-right:auto}
.sec-eyebrow{
  display:inline-flex;align-items:center;gap:6px;
  font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;
  color:var(--blue);background:var(--blue-soft);padding:4px 12px;border-radius:999px;margin-bottom:12px;
}
.sec-head h2{
  font-size:clamp(26px,3.4vw,40px);font-weight:800;line-height:1.14;
  letter-spacing:-0.025em;color:var(--navy);margin-bottom:12px;
}
.sec-head p{font-size:16px;color:var(--muted);line-height:1.7}

/* Compositor-safe scroll reveal */
@media (prefers-reduced-motion: no-preference){
  @supports ((animation-timeline: view()) and (animation-range: entry)){
    @keyframes fadeUp{
      from{opacity:0;transform:translate3d(0,22px,0)}
      to{opacity:1;transform:translate3d(0,0,0)}
    }
    .reveal{
      animation:fadeUp auto ease-out both;
      animation-timeline:view();
      animation-range:entry 0% entry 28%;
    }
  }
}
.reveal-fb{opacity:0;transform:translate3d(0,18px,0);transition:opacity .48s ease, transform .48s cubic-bezier(.22,1,.36,1)}
.reveal-fb.visible{opacity:1;transform:translate3d(0,0,0)}

/* ── WHY CHOOSE (4 FEATURE CARDS) ── */
.why-grid{display:grid;grid-template-columns:1fr;gap:18px}
.why-card{
  background:#fff;border:1px solid var(--border);border-radius:var(--radius);
  padding:28px 24px;box-shadow:var(--shadow-xs);
  transition:transform .24s cubic-bezier(.22,1,.36,1), box-shadow .24s ease, border-color .24s ease;
}
.why-card:hover{transform:translateY(-5px);border-color:rgba(37,99,235,0.28);box-shadow:var(--shadow-md)}
.why-ico{
  width:48px;height:48px;border-radius:12px;
  display:flex;align-items:center;justify-content:center;margin-bottom:18px;
}
.why-ico.blue{background:var(--blue-soft);color:var(--blue)}
.why-ico.violet{background:var(--violet-soft);color:var(--violet)}
.why-ico.emerald{background:var(--emerald-soft);color:var(--emerald-dark)}
.why-ico.navy{background:#e2e8f0;color:var(--navy)}
.why-card h3{font-size:17.5px;font-weight:700;color:var(--navy);margin-bottom:8px}
.why-card p{font-size:14.5px;color:var(--muted);line-height:1.65}

/* ── HOW IT WORKS (3-STEP TIMELINE) ── */
.timeline{display:grid;grid-template-columns:1fr;gap:22px;position:relative}
.step-card{
  background:#fff;border:1px solid var(--border);border-radius:var(--radius);
  padding:28px 24px;text-align:center;box-shadow:var(--shadow-xs);position:relative;z-index:1;
  transition:transform .22s ease, box-shadow .22s ease;
}
.step-card:hover{transform:translateY(-4px);box-shadow:var(--shadow-md)}
.step-badge{
  width:44px;height:44px;border-radius:50%;margin:0 auto 16px;
  background:linear-gradient(135deg,var(--blue),var(--violet));color:#fff;
  font-family:'Plus Jakarta Sans',sans-serif;font-weight:800;font-size:15px;
  display:flex;align-items:center;justify-content:center;
  box-shadow:0 10px 20px -6px rgba(37,99,235,0.45);
}
.step-illus{
  width:72px;height:52px;margin:0 auto 16px;
  background:var(--bg-subtle);border:1px solid var(--border);border-radius:12px;
  display:flex;align-items:center;justify-content:center;color:var(--blue);
}
.step-card h3{font-size:17.5px;font-weight:700;color:var(--navy);margin-bottom:8px}
.step-card p{font-size:14.5px;color:var(--muted);line-height:1.65}

/* ── AFFILIATE MARKETPLACE ── */
.cat-filters{display:flex;flex-wrap:wrap;justify-content:center;gap:8px;margin-bottom:32px}
.cat-btn{
  background:#fff;border:1px solid var(--border-strong);color:var(--text-2);
  border-radius:999px;padding:8px 16px;font-size:13px;font-weight:600;cursor:pointer;
  transition:background-color .2s, color .2s, border-color .2s;
}
.cat-btn:hover{border-color:var(--blue);color:var(--blue)}
.cat-btn.active{background:var(--navy);color:#fff;border-color:var(--navy)}

.offers-grid{display:grid;grid-template-columns:1fr;gap:18px}
.offer-card{
  background:#fff;border:1px solid var(--border);border-radius:var(--radius);
  padding:22px;box-shadow:var(--shadow-xs);
  display:flex;flex-direction:column;justify-content:space-between;gap:18px;
  transition:transform .22s ease, box-shadow .22s ease, border-color .22s ease;
}
.offer-card:hover{transform:translateY(-4px);border-color:rgba(37,99,235,0.28);box-shadow:var(--shadow-md)}
.offer-card[hidden]{display:none}
.offer-top{display:flex;align-items:flex-start;justify-content:space-between;gap:12px}
.offer-thumb{
  width:46px;height:46px;border-radius:12px;
  display:flex;align-items:center;justify-content:center;
  font-family:'Plus Jakarta Sans',sans-serif;font-weight:800;font-size:15px;flex-shrink:0;
}
.offer-cat{
  font-size:11.5px;font-weight:700;padding:4px 10px;border-radius:999px;
  background:var(--bg-muted);color:var(--text-2);
}
.offer-name{font-size:17px;font-weight:700;color:var(--navy);margin:12px 0 8px}
.offer-meta{display:grid;grid-template-columns:repeat(2,1fr);gap:8px;padding:12px;background:var(--bg-subtle);border-radius:12px;border:1px solid var(--border)}
.om-item span{display:block;font-size:11px;color:var(--muted);font-weight:600}
.om-item strong{font-size:13px;color:var(--navy);font-weight:700}
.offer-foot{display:flex;align-items:center;justify-content:space-between;gap:12px;padding-top:12px;border-top:1px solid var(--border)}
.offer-pay{font-family:'Plus Jakarta Sans',sans-serif;font-size:22px;font-weight:800;color:var(--emerald-dark);line-height:1}
.offer-pay small{display:block;font-family:'Inter',sans-serif;font-size:11px;font-weight:600;color:var(--muted);margin-top:2px}

/* Native Offer Details Dialog */
dialog.offer-dialog{
  margin:auto;width:min(480px, calc(100% - 32px));
  border:1px solid var(--border);border-radius:20px;padding:28px;
  box-shadow:0 32px 64px -16px rgba(11,19,43,0.32);background:#fff;color:var(--text);
}
dialog.offer-dialog::backdrop{background:rgba(11,19,43,0.52);backdrop-filter:blur(4px)}
.dlg-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:14px}
.dlg-close{
  background:var(--bg-muted);border:none;width:32px;height:32px;border-radius:8px;
  font-size:18px;cursor:pointer;color:var(--text-2);
}
.dlg-grid{display:grid;grid-template-columns:repeat(2,1fr);gap:10px;margin:16px 0 22px}
.dlg-cell{background:var(--bg-subtle);border:1px solid var(--border);border-radius:11px;padding:10px 12px}
.dlg-cell span{display:block;font-size:11px;color:var(--muted);font-weight:600}
.dlg-cell strong{font-size:14px;color:var(--navy)}

/* ── ADVANCED DASHBOARD PREVIEW ── */
.adv-shell{
  background:#fff;border:1px solid var(--border-strong);border-radius:22px;
  box-shadow:var(--shadow-lg);overflow:hidden;
}
.adv-bar{
  background:var(--navy);color:#e2e8f0;padding:14px 20px;
  display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;
}
.adv-bar-left{display:flex;align-items:center;gap:10px;font-size:13px;font-weight:600}
.adv-tabs{display:flex;gap:6px;flex-wrap:wrap}
.adv-tab{
  background:rgba(255,255,255,0.08);color:#cbd5e1;border:none;
  border-radius:8px;padding:6px 12px;font-size:12px;font-weight:600;cursor:pointer;
}
.adv-tab.active{background:var(--blue);color:#fff}
.adv-body{padding:22px;display:grid;grid-template-columns:1fr;gap:20px}
.adv-kpis{display:grid;grid-template-columns:repeat(2,1fr);gap:12px}
.adv-kpi{
  background:var(--bg-subtle);border:1px solid var(--border);border-radius:14px;padding:16px;
}
.adv-kpi-l{font-size:12px;font-weight:600;color:var(--muted)}
.adv-kpi-v{font-family:'Plus Jakarta Sans',sans-serif;font-size:24px;font-weight:800;color:var(--navy);margin:4px 0 2px}
.adv-kpi-d{font-size:12px;font-weight:600;color:var(--emerald-dark)}
.adv-panels{display:grid;grid-template-columns:1fr;gap:18px}
.adv-panel{
  background:var(--bg-subtle);border:1px solid var(--border);border-radius:14px;padding:18px;
}
.adv-panel h3{font-size:14.5px;font-weight:700;color:var(--navy);margin-bottom:14px;display:flex;justify-content:space-between;align-items:center}
.adv-table{width:100%;border-collapse:collapse;font-size:13px}
.adv-table th{text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);padding:0 8px 10px 0;border-bottom:1px solid var(--border)}
.adv-table td{padding:10px 8px 10px 0;border-bottom:1px solid var(--border);color:var(--text-2);font-weight:500}
.adv-table tr:last-child td{border-bottom:none}
.pill-ok{background:var(--emerald-soft);color:var(--emerald-dark);padding:3px 9px;border-radius:999px;font-size:11px;font-weight:700}
.pill-warn{background:#fef3c7;color:#b45309;padding:3px 9px;border-radius:999px;font-size:11px;font-weight:700}
.traffic-row{display:flex;align-items:center;gap:10px;margin-bottom:10px;font-size:12.5px;font-weight:600}
.traffic-row:last-child{margin-bottom:0}
.t-lbl{width:88px;color:var(--text-2);flex-shrink:0}
.t-bar{flex:1;height:8px;background:#e2e8f0;border-radius:999px;overflow:hidden}
.t-fill{height:100%;border-radius:999px;background:linear-gradient(90deg,var(--blue),var(--violet))}
.t-val{width:42px;text-align:right;color:var(--navy)}

/* ── AUDIENCE SECTIONS (AFFILIATES & ADVERTISERS) ── */
.split-grid{display:grid;grid-template-columns:1fr;gap:36px;align-items:center}
.check-stack{display:flex;flex-direction:column;gap:14px;margin:24px 0 28px}
.check-row{display:flex;align-items:flex-start;gap:12px;font-size:15px;color:var(--text-2)}
.check-ico{
  width:22px;height:22px;border-radius:50%;background:var(--blue-soft);color:var(--blue);
  display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:2px;font-weight:800;font-size:12px;
}
.check-ico.emerald{background:var(--emerald-soft);color:var(--emerald-dark)}
.audience-card{
  background:#fff;border:1px solid var(--border);border-radius:20px;padding:26px;
  box-shadow:var(--shadow-md);
}
.aud-row{
  display:flex;align-items:center;justify-content:space-between;gap:12px;
  padding:13px 14px;background:var(--bg-subtle);border:1px solid var(--border);border-radius:12px;margin-bottom:10px;
}
.aud-row:last-child{margin-bottom:0}
.aud-row strong{font-size:14px;color:var(--navy);display:block}
.aud-row span{font-size:12px;color:var(--muted)}
.aud-val{font-family:'Plus Jakarta Sans',sans-serif;font-size:16px;font-weight:800;color:var(--blue)}
.aud-val.emerald{color:var(--emerald-dark)}

/* ── TESTIMONIALS ── */
.testi-grid{display:grid;grid-template-columns:1fr;gap:18px}
.testi-card{
  background:#fff;border:1px solid var(--border);border-radius:var(--radius);padding:26px;
  box-shadow:var(--shadow-xs);display:flex;flex-direction:column;justify-content:space-between;gap:20px;
}
.stars{color:var(--amber);font-size:15px;letter-spacing:2px;margin-bottom:10px}
.testi-quote{font-size:14.5px;color:var(--text-2);line-height:1.7}
.testi-user{display:flex;align-items:center;gap:12px;padding-top:14px;border-top:1px solid var(--border)}
.avatar{
  width:44px;height:44px;border-radius:50%;overflow:hidden;flex-shrink:0;
  display:flex;align-items:center;justify-content:center;color:#fff;font-weight:700;font-size:14px;
}
.testi-name{font-size:14.5px;font-weight:700;color:var(--navy)}
.testi-role{font-size:12.5px;color:var(--muted)}

/* ── FAQ ACCORDION ── */
.faq-list{max-width:820px;margin:0 auto;display:flex;flex-direction:column;gap:12px}
details.faq-item{
  background:#fff;border:1px solid var(--border);border-radius:14px;
  box-shadow:var(--shadow-xs);overflow:hidden;transition:border-color .2s ease;
}
details.faq-item[open]{border-color:rgba(37,99,235,0.32);box-shadow:var(--shadow-sm)}
details.faq-item summary{
  list-style:none;cursor:pointer;padding:19px 22px;
  font-family:'Plus Jakarta Sans',sans-serif;font-size:15.5px;font-weight:700;color:var(--navy);
  display:flex;align-items:center;justify-content:space-between;gap:16px;
}
details.faq-item summary::-webkit-details-marker{display:none}
.faq-plus{
  width:28px;height:28px;border-radius:8px;background:var(--bg-muted);color:var(--navy);
  display:inline-flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;
  transition:transform .2s ease, background-color .2s ease, color .2s ease;
}
details.faq-item[open] .faq-plus{transform:rotate(45deg);background:var(--blue);color:#fff}
.faq-ans{padding:0 22px 20px;font-size:14.5px;color:var(--muted);line-height:1.72}

/* ── FINAL CTA ── */
.cta-section{padding:32px 0 84px}
.cta-banner{
  background:linear-gradient(135deg, var(--navy) 0%, #172554 48%, #2563eb 100%);
  border-radius:24px;padding:52px 28px;text-align:center;color:#fff;
  position:relative;overflow:hidden;
  box-shadow:0 28px 60px -18px rgba(11,19,43,0.42);
}
.cta-banner::before{
  content:'';position:absolute;top:-110px;right:-70px;width:340px;height:340px;border-radius:50%;
  background:radial-gradient(circle, rgba(99,102,241,0.38) 0%, transparent 70%);pointer-events:none;
}
.cta-banner h2{font-size:clamp(28px,3.8vw,42px);font-weight:800;letter-spacing:-0.025em;margin-bottom:12px;position:relative}
.cta-banner p{font-size:16.5px;color:#cbd5e1;max-width:560px;margin:0 auto 28px;position:relative}
.cta-btns{display:flex;justify-content:center;flex-wrap:wrap;gap:12px;position:relative}

/* ── FOOTER ── */
footer{background:var(--navy);color:#cbd5e1;padding:64px 0 32px}
.footer-grid{display:grid;grid-template-columns:1fr;gap:34px;margin-bottom:44px}
footer .brand-text{color:#fff}
.footer-desc{font-size:14px;color:#94a3b8;line-height:1.7;margin:14px 0 20px;max-width:300px}
.social-links{display:flex;gap:10px}
.soc{
  width:36px;height:36px;border-radius:9px;background:rgba(255,255,255,0.08);
  border:1px solid rgba(255,255,255,0.12);color:#e2e8f0;
  display:inline-flex;align-items:center;justify-content:center;transition:background-color .2s, transform .2s;
}
.soc:hover{background:var(--blue);border-color:var(--blue);color:#fff;transform:translateY(-2px)}
footer h4{font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#fff;margin-bottom:14px}
.f-list{list-style:none;display:flex;flex-direction:column;gap:9px}
.f-list a{font-size:14px;color:#94a3b8;transition:color .2s}
.f-list a:hover{color:#fff}
.footer-bottom{
  padding-top:24px;border-top:1px solid rgba(255,255,255,0.10);
  display:flex;flex-direction:column;gap:12px;align-items:center;text-align:center;
}
.legal-links{display:flex;flex-wrap:wrap;justify-content:center;gap:16px}
.legal-links a{font-size:13px;color:#94a3b8}
.legal-links a:hover{color:#fff}
.copy{font-size:13px;color:#64748b}

/* ── TABLET & DESKTOP BREAKPOINTS (MOBILE-FIRST) ── */
@media (min-width:640px){
  .stats-grid{grid-template-columns:repeat(4,1fr)}
  .why-grid{grid-template-columns:repeat(2,1fr)}
  .offers-grid{grid-template-columns:repeat(2,1fr)}
  .adv-kpis{grid-template-columns:repeat(4,1fr)}
  .footer-grid{grid-template-columns:repeat(2,1fr)}
}
@media (min-width:960px){
  .container{padding:0 28px}
  .nav-links,.nav-cta{display:flex}
  .menu-btn,.mobile-drawer{display:none!important}
  .hero{padding:84px 0 96px}
  .hero-grid{grid-template-columns:1.02fr 0.98fr;gap:52px}
  .float-widget{display:flex}
  .section{padding:96px 0}
  .why-grid{grid-template-columns:repeat(4,1fr)}
  .timeline{grid-template-columns:repeat(3,1fr);gap:28px}
  .timeline::before{
    content:'';position:absolute;top:50px;left:16%;right:16%;height:2px;
    background:linear-gradient(90deg,rgba(37,99,235,0.25),rgba(99,102,241,0.45),rgba(37,99,235,0.25));
    z-index:0;
  }
  .offers-grid{grid-template-columns:repeat(3,1fr)}
  .adv-panels{grid-template-columns:1.25fr 0.75fr}
  .split-grid{grid-template-columns:1fr 1fr;gap:56px}
  .split-grid.reverse .split-visual{order:-1}
  .testi-grid{grid-template-columns:repeat(3,1fr)}
  .cta-banner{padding:68px 48px}
  .footer-grid{grid-template-columns:1.5fr 1fr 1fr 1fr 1.2fr}
  .footer-bottom{flex-direction:row;justify-content:space-between;text-align:left}
}
</style>
</head>
<body id="home">

<!-- 2. STICKY NAVIGATION BAR -->
<header class="navbar" id="navbar">
  <div class="container nav-inner">
    <a href="#home" class="brand">
      <?php if ($navLogo): ?>
        <img src="<?= htmlspecialchars($navLogo) ?>" alt="<?= htmlspecialchars($siteName) ?>" style="max-height:36px;width:auto">
      <?php else: ?>
        <span class="brand-badge" aria-hidden="true"><?= htmlspecialchars(strtoupper(substr($siteName, 0, 1))) ?></span>
        <span class="brand-text"><?= htmlspecialchars($siteName) ?></span>
      <?php endif; ?>
    </a>

    <nav aria-label="Main navigation">
      <ul class="nav-links">
        <li><a href="#home">Home</a></li>
        <li><a href="#affiliates">For Affiliates</a></li>
        <li><a href="#advertisers">For Advertisers</a></li>
        <li><a href="#marketplace">Marketplace</a></li>
        <li><a href="#about">About Us</a></li>
        <li><a href="#resources">Resources</a></li>
      </ul>
    </nav>

    <div class="nav-cta">
      <a href="/login" class="btn btn-ghost">Login</a>
      <a href="/register" class="btn btn-primary">Join as Affiliate</a>
    </div>

    <button type="button" class="menu-btn" id="menuBtn" aria-label="Toggle navigation menu" aria-expanded="false">
      <span></span><span></span><span></span>
    </button>
  </div>

  <div class="mobile-drawer" id="mobileDrawer">
    <a href="#home">Home</a>
    <a href="#affiliates">For Affiliates</a>
    <a href="#advertisers">For Advertisers</a>
    <a href="#marketplace">Marketplace</a>
    <a href="#about">About Us</a>
    <a href="#resources">Resources</a>
    <div class="mobile-drawer-cta">
      <a href="/login" class="btn btn-secondary">Login</a>
      <a href="/register" class="btn btn-primary">Join as Affiliate</a>
    </div>
  </div>
</header>

<main>
  <!-- 3. HERO SECTION -->
  <section class="hero">
    <div class="container hero-grid">
      <div>
        <div class="hero-pill">
          <span class="hero-pill-dot" aria-hidden="true"></span>
          <span>Global Performance Marketing Infrastructure</span>
        </div>

        <h1>Grow Your Revenue. <span class="accent">Unlock Unlimited Opportunities.</span></h1>

        <p class="hero-sub">
          Connect with premium advertisers, discover high-converting offers, and maximize your earnings with a powerful affiliate marketing platform.
        </p>

        <div class="hero-btns">
          <a href="/register" class="btn btn-primary btn-lg">Join as an Affiliate &rarr;</a>
          <a href="/register?role=advertiser" class="btn btn-secondary btn-lg">Become an Advertiser</a>
        </div>

        <div class="hero-trust">
          <span>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
            Free Registration
          </span>
          <span>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
            Real-Time S2S Tracking
          </span>
          <span>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
            Weekly On-Time Payouts
          </span>
        </div>
      </div>

      <!-- Custom 3D Dashboard Visualization -->
      <div class="hero-visual" id="heroVisual">
        <div class="hero-dash" id="heroDash">
          <div class="hd-top">
            <div class="hd-dots">
              <i style="background:#ef4444"></i>
              <i style="background:#f59e0b"></i>
              <i style="background:#10b981"></i>
              <span class="hd-label"><?= htmlspecialchars($siteName) ?> Analytics</span>
            </div>
            <span class="hd-live">&#9679; Live</span>
          </div>

          <div class="hd-metrics">
            <div class="hd-m">
              <div class="hd-m-lbl">Total Revenue</div>
              <div class="hd-m-val">$84,620</div>
              <div class="hd-m-chg">&#8593; +28.4% this month</div>
            </div>
            <div class="hd-m">
              <div class="hd-m-lbl">Total Clicks</div>
              <div class="hd-m-val">142,890</div>
              <div class="hd-m-chg">&#8593; +14.2% vs last wk</div>
            </div>
            <div class="hd-m">
              <div class="hd-m-lbl">Conversions</div>
              <div class="hd-m-val">6,845</div>
              <div class="hd-m-chg">&#8593; +19.8% approved</div>
            </div>
            <div class="hd-m">
              <div class="hd-m-lbl">Conversion Rate</div>
              <div class="hd-m-val">4.79%</div>
              <div class="hd-m-chg">EPC $0.59 avg</div>
            </div>
          </div>

          <div class="hd-chart">
            <div class="hd-chart-head">
              <span>Earnings Analytics &amp; Performance</span>
              <strong>+34.6% Growth</strong>
            </div>
            <svg viewBox="0 0 360 88" fill="none" style="width:100%;height:88px" aria-hidden="true">
              <defs>
                <linearGradient id="heroChartFill" x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0%" stop-color="#2563eb" stop-opacity="0.22"/>
                  <stop offset="100%" stop-color="#6366f1" stop-opacity="0.01"/>
                </linearGradient>
                <linearGradient id="heroChartStroke" x1="0" y1="0" x2="1" y2="0">
                  <stop offset="0%" stop-color="#2563eb"/>
                  <stop offset="100%" stop-color="#6366f1"/>
                </linearGradient>
              </defs>
              <line x1="0" y1="24" x2="360" y2="24" stroke="rgba(15,23,42,0.06)" stroke-dasharray="3 3"/>
              <line x1="0" y1="54" x2="360" y2="54" stroke="rgba(15,23,42,0.06)" stroke-dasharray="3 3"/>
              <path d="M0 74 L52 64 L104 58 L156 44 L208 38 L260 22 L312 16 L360 8 L360 88 L0 88 Z" fill="url(#heroChartFill)"/>
              <path d="M0 74 L52 64 L104 58 L156 44 L208 38 L260 22 L312 16 L360 8" stroke="url(#heroChartStroke)" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/>
              <circle cx="156" cy="44" r="3.5" fill="#2563eb" stroke="#fff" stroke-width="2"/>
              <circle cx="260" cy="22" r="3.5" fill="#6366f1" stroke="#fff" stroke-width="2"/>
              <circle cx="360" cy="8" r="4.5" fill="#10b981" stroke="#fff" stroke-width="2"/>
            </svg>
          </div>

          <div class="hd-activity">
            <div class="hd-act-title">Recent Activity</div>
            <div class="hd-act-row">
              <span class="hd-act-left"><span class="hd-act-dot"></span>NovaBank Smart Credit &middot; US</span>
              <span class="hd-act-val">+$65.00</span>
            </div>
            <div class="hd-act-row">
              <span class="hd-act-left"><span class="hd-act-dot"></span>ShieldVPN Pro Suite &middot; UK</span>
              <span class="hd-act-val">+$38.00</span>
            </div>
          </div>

          <!-- Floating 3D Analytics Cards -->
          <div class="float-widget fw-top">
            <div class="fw-ico green" aria-hidden="true">&#10003;</div>
            <div>
              <div class="fw-l">Weekly Payout</div>
              <div class="fw-v">$4,280 Sent</div>
            </div>
          </div>

          <div class="float-widget fw-bottom">
            <div class="fw-ico blue" aria-hidden="true">S2S</div>
            <div>
              <div class="fw-l">Postback Speed</div>
              <div class="fw-v">12ms Global Avg</div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- 4. TRUSTED STATISTICS SECTION -->
  <section class="stats-section" id="about" aria-label="Platform statistics">
    <div class="container">
      <div class="stats-grid reveal">
        <div class="stat-box">
          <span class="stat-num" data-counter="10000" data-suffix="+">10,000+</span>
          <span class="stat-lbl">Active Affiliates</span>
        </div>
        <div class="stat-box">
          <span class="stat-num" data-counter="500" data-suffix="+">500+</span>
          <span class="stat-lbl">Premium Offers</span>
        </div>
        <div class="stat-box">
          <span class="stat-num" data-counter="200" data-suffix="+">200+</span>
          <span class="stat-lbl">Advertisers</span>
        </div>
        <div class="stat-box">
          <span class="stat-num" data-counter="150" data-suffix="+">150+</span>
          <span class="stat-lbl">Countries Supported</span>
        </div>
      </div>
    </div>
  </section>

  <!-- 5. WHY CHOOSE OUR PLATFORM -->
  <section class="section">
    <div class="container">
      <div class="sec-head center reveal">
        <span class="sec-eyebrow">Why Choose <?= htmlspecialchars($siteName) ?></span>
        <h2>Enterprise Performance Technology Built for Scale</h2>
        <p>Everything publishers and advertisers need to maximize conversion yield, protect traffic integrity, and scale revenue globally.</p>
      </div>

      <div class="why-grid">
        <article class="why-card reveal">
          <div class="why-ico blue" aria-hidden="true">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>
          </div>
          <h3>High-Converting Offers</h3>
          <p>Direct advertiser partnerships across top-performing verticals with exclusive CPA payouts and pre-tested funnels.</p>
        </article>

        <article class="why-card reveal">
          <div class="why-ico violet" aria-hidden="true">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
          </div>
          <h3>Real-Time Tracking</h3>
          <p>Cookieless direct linking, instant S2S postbacks, and granular SubID analytics with sub-15ms global redirect speed.</p>
        </article>

        <article class="why-card reveal">
          <div class="why-ico emerald" aria-hidden="true">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
          </div>
          <h3>Reliable &amp; On-Time Payments</h3>
          <p>Automated weekly and bi-weekly settlements via USDT, Wire Transfer, Wise, PayPal, and Payoneer with zero hidden delays.</p>
        </article>

        <article class="why-card reveal">
          <div class="why-ico navy" aria-hidden="true">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
          </div>
          <h3>Advanced Fraud Protection</h3>
          <p>Built-in proxy, VPN, bot, and CTIT anomaly detection protects campaign ROI and preserves long-term advertiser trust.</p>
        </article>
      </div>
    </div>
  </section>

  <!-- 6. HOW IT WORKS (3-STEP HORIZONTAL TIMELINE) -->
  <section class="section section-subtle">
    <div class="container">
      <div class="sec-head center reveal">
        <span class="sec-eyebrow">How It Works</span>
        <h2>From Registration to Revenue in Three Steps</h2>
        <p>Get approved quickly, launch proven campaigns, and monitor every click and commission in real time.</p>
      </div>

      <div class="timeline">
        <div class="step-card reveal">
          <div class="step-badge">1</div>
          <div class="step-illus" aria-hidden="true">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
          </div>
          <h3>Create Your Free Account</h3>
          <p>Sign up in under two minutes with zero setup fees and receive fast onboarding approval from our partner team.</p>
        </div>

        <div class="step-card reveal">
          <div class="step-badge">2</div>
          <div class="step-illus" aria-hidden="true">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><path d="M11 8v6M8 11h6"/></svg>
          </div>
          <h3>Discover &amp; Promote Offers</h3>
          <p>Browse 500+ vetted offers by vertical, GEO, and payout model, then generate tracking links or Smartlinks instantly.</p>
        </div>

        <div class="step-card reveal">
          <div class="step-badge">3</div>
          <div class="step-illus" aria-hidden="true">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
          </div>
          <h3>Track Performance &amp; Earn Money</h3>
          <p>Optimize campaigns using real-time conversion analytics and withdraw your earnings reliably every week.</p>
        </div>
      </div>
    </div>
  </section>

  <!-- 7. AFFILIATE MARKETPLACE SECTION -->
  <section class="section" id="marketplace">
    <div class="container">
      <div class="sec-head center reveal">
        <span class="sec-eyebrow">Affiliate Marketplace</span>
        <h2>Discover High-Payout Offers Across Top Verticals</h2>
        <p>Filter curated CPA, CPL, and SOI campaigns from direct global advertisers ready to scale your traffic.</p>
      </div>

      <div class="cat-filters" role="group" aria-label="Filter offers by category">
        <button type="button" class="cat-btn active" data-cat="All">All Verticals</button>
        <button type="button" class="cat-btn" data-cat="Dating">Dating</button>
        <button type="button" class="cat-btn" data-cat="Sweepstakes">Sweepstakes</button>
        <button type="button" class="cat-btn" data-cat="Finance">Finance</button>
        <button type="button" class="cat-btn" data-cat="Health">Health</button>
        <button type="button" class="cat-btn" data-cat="Gaming">Gaming</button>
        <button type="button" class="cat-btn" data-cat="Software">Software</button>
      </div>

      <div class="offers-grid" id="offersGrid">
        <?php foreach ($marketplaceOffers as $o): ?>
        <article class="offer-card reveal" data-category="<?= htmlspecialchars($o['category']) ?>">
          <div>
            <div class="offer-top">
              <div class="offer-thumb" style="background:<?= $o['bg'] ?>;color:<?= $o['color'] ?>"><?= htmlspecialchars($o['code']) ?></div>
              <span class="offer-cat"><?= htmlspecialchars($o['category']) ?></span>
            </div>
            <h3 class="offer-name"><?= htmlspecialchars($o['name']) ?></h3>
            <div class="offer-meta">
              <div class="om-item"><span>GEO Targeting</span><strong><?= htmlspecialchars($o['geo']) ?></strong></div>
              <div class="om-item"><span>Conversion Type</span><strong><?= htmlspecialchars($o['type']) ?></strong></div>
            </div>
          </div>
          <div class="offer-foot">
            <div class="offer-pay"><?= htmlspecialchars($o['payout']) ?><small>CPA Payout</small></div>
            <button
              type="button"
              class="btn btn-secondary offer-detail-btn"
              data-name="<?= htmlspecialchars($o['name']) ?>"
              data-category="<?= htmlspecialchars($o['category']) ?>"
              data-geo="<?= htmlspecialchars($o['geo']) ?>"
              data-payout="<?= htmlspecialchars($o['payout']) ?>"
              data-type="<?= htmlspecialchars($o['type']) ?>"
              data-cr="<?= htmlspecialchars($o['cr']) ?>"
              data-desc="<?= htmlspecialchars($o['desc']) ?>"
            >View Details</button>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- 8. ADVANCED DASHBOARD PREVIEW -->
  <section class="section section-subtle">
    <div class="container">
      <div class="sec-head center reveal">
        <span class="sec-eyebrow">Analytics Suite</span>
        <h2>A Command Center Engineered for Data-Driven Affiliates</h2>
        <p>Inspect real-time revenue, offer conversion rates, traffic distribution, and transparent payment history in one unified workspace.</p>
      </div>

      <div class="adv-shell reveal">
        <div class="adv-bar">
          <div class="adv-bar-left">
            <span style="width:9px;height:9px;border-radius:50%;background:#10b981;display:inline-block"></span>
            <span><?= htmlspecialchars($siteName) ?> Partner Portal &mdash; Live Overview</span>
          </div>
          <div class="adv-tabs" aria-hidden="true">
            <span class="adv-tab active">Last 30 Days</span>
            <span class="adv-tab">Real-Time S2S</span>
            <span class="adv-tab">Export CSV</span>
          </div>
        </div>

        <div class="adv-body">
          <div class="adv-kpis">
            <div class="adv-kpi">
              <div class="adv-kpi-l">Earnings Overview</div>
              <div class="adv-kpi-v">$128,450</div>
              <div class="adv-kpi-d">&#8593; +31.2% vs prior period</div>
            </div>
            <div class="adv-kpi">
              <div class="adv-kpi-l">Total Clicks</div>
              <div class="adv-kpi-v">412,680</div>
              <div class="adv-kpi-d">99.4% Clean Traffic</div>
            </div>
            <div class="adv-kpi">
              <div class="adv-kpi-l">Approved Conversions</div>
              <div class="adv-kpi-v">19,820</div>
              <div class="adv-kpi-d">4.80% Avg CR</div>
            </div>
            <div class="adv-kpi">
              <div class="adv-kpi-l">Next Scheduled Payout</div>
              <div class="adv-kpi-v">$14,920</div>
              <div class="adv-kpi-d">Friday &middot; USDT TRC-20</div>
            </div>
          </div>

          <div class="adv-panels">
            <!-- Left: Revenue Chart + Offer Performance -->
            <div style="display:flex;flex-direction:column;gap:18px">
              <div class="adv-panel">
                <h3><span>Revenue Analytics</span><span class="pill-ok">+34% MoM</span></h3>
                <svg viewBox="0 0 540 130" fill="none" style="width:100%;height:130px" aria-hidden="true">
                  <defs>
                    <linearGradient id="advGrad" x1="0" y1="0" x2="0" y2="1">
                      <stop offset="0%" stop-color="#2563eb" stop-opacity="0.22"/>
                      <stop offset="100%" stop-color="#2563eb" stop-opacity="0"/>
                    </linearGradient>
                  </defs>
                  <line x1="0" y1="32" x2="540" y2="32" stroke="rgba(15,23,42,0.06)" stroke-dasharray="4 4"/>
                  <line x1="0" y1="74" x2="540" y2="74" stroke="rgba(15,23,42,0.06)" stroke-dasharray="4 4"/>
                  <path d="M0 112 L75 96 L150 86 L225 68 L300 58 L375 38 L450 26 L540 12 L540 130 L0 130 Z" fill="url(#advGrad)"/>
                  <path d="M0 112 L75 96 L150 86 L225 68 L300 58 L375 38 L450 26 L540 12" stroke="#2563eb" stroke-width="2.8" stroke-linecap="round"/>
                  <circle cx="225" cy="68" r="4" fill="#2563eb" stroke="#fff" stroke-width="2"/>
                  <circle cx="375" cy="38" r="4" fill="#6366f1" stroke="#fff" stroke-width="2"/>
                  <circle cx="540" cy="12" r="5" fill="#10b981" stroke="#fff" stroke-width="2"/>
                </svg>
              </div>

              <div class="adv-panel">
                <h3><span>Offer Performance</span><span style="font-size:12px;color:var(--muted);font-weight:500">Top Active Campaigns</span></h3>
                <table class="adv-table">
                  <thead>
                    <tr><th>Campaign</th><th>Payout</th><th>Status</th></tr>
                  </thead>
                  <tbody>
                    <?php foreach (array_slice($topCampaigns, 0, 3) as $tc): ?>
                    <tr>
                      <td style="color:var(--navy);font-weight:600"><?= htmlspecialchars($tc['name']) ?></td>
                      <td style="font-weight:700;color:var(--navy)"><?= htmlspecialchars($tc['payout']) ?></td>
                      <td><span class="<?= $tc['status'] === 'active' ? 'pill-ok' : 'pill-warn' ?>"><?= ucfirst($tc['status']) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>

            <!-- Right: Traffic Analytics + Payment History -->
            <div style="display:flex;flex-direction:column;gap:18px">
              <div class="adv-panel">
                <h3><span>Traffic Analytics</span><span style="font-size:12px;color:var(--muted);font-weight:500">By Top GEO</span></h3>
                <div class="traffic-row"><span class="t-lbl">United States</span><div class="t-bar"><div class="t-fill" style="width:78%"></div></div><span class="t-val">38%</span></div>
                <div class="traffic-row"><span class="t-lbl">United Kingdom</span><div class="t-bar"><div class="t-fill" style="width:52%"></div></div><span class="t-val">22%</span></div>
                <div class="traffic-row"><span class="t-lbl">Germany</span><div class="t-bar"><div class="t-fill" style="width:41%"></div></div><span class="t-val">18%</span></div>
                <div class="traffic-row"><span class="t-lbl">Canada</span><div class="t-bar"><div class="t-fill" style="width:29%"></div></div><span class="t-val">12%</span></div>
                <div class="traffic-row"><span class="t-lbl">Other GEOs</span><div class="t-bar"><div class="t-fill" style="width:20%"></div></div><span class="t-val">10%</span></div>
              </div>

              <div class="adv-panel">
                <h3><span>Payment History</span><span class="pill-ok">100% On-Time</span></h3>
                <table class="adv-table">
                  <thead>
                    <tr><th>Invoice</th><th>Method</th><th>Amount</th></tr>
                  </thead>
                  <tbody>
                    <tr><td>#INV-4092</td><td>USDT TRC-20</td><td style="font-weight:700;color:var(--emerald-dark)">$12,480</td></tr>
                    <tr><td>#INV-4041</td><td>Bank Wire</td><td style="font-weight:700;color:var(--emerald-dark)">$9,850</td></tr>
                    <tr><td>#INV-3988</td><td>Wise USD</td><td style="font-weight:700;color:var(--emerald-dark)">$11,210</td></tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- 9A. FOR AFFILIATES SECTION -->
  <section class="section" id="affiliates">
    <div class="container split-grid">
      <div class="reveal">
        <span class="sec-eyebrow">For Affiliates</span>
        <h2 style="font-size:clamp(28px,3.4vw,40px);font-weight:800;line-height:1.14;letter-spacing:-0.025em;color:var(--navy);margin-bottom:14px">
          Turn Your Traffic Into Revenue.
        </h2>
        <p style="font-size:16px;color:var(--muted);line-height:1.72">
          Monetize search, social, native, email, and display traffic with direct offers engineered for maximum EPC and complete reporting clarity.
        </p>

        <div class="check-stack">
          <div class="check-row"><span class="check-ico">&#10003;</span><span><strong>Premium Direct Offers</strong> &mdash; Exclusive CPA, CPL, and SOI campaigns with private volume bumps.</span></div>
          <div class="check-row"><span class="check-ico">&#10003;</span><span><strong>Advanced Tracking</strong> &mdash; Instant S2S postbacks, cookieless JS SDK, and AI Smartlinks.</span></div>
          <div class="check-row"><span class="check-ico">&#10003;</span><span><strong>Transparent Reporting</strong> &mdash; Live 5-SubID pivot reports with instant CSV exports.</span></div>
          <div class="check-row"><span class="check-ico">&#10003;</span><span><strong>Reliable Weekly Payments</strong> &mdash; Get paid on schedule via USDT, Wire, Wise, PayPal, or Payoneer.</span></div>
        </div>

        <a href="/register" class="btn btn-primary btn-lg">Join as an Affiliate &rarr;</a>
      </div>

      <div class="split-visual reveal">
        <div class="audience-card">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
            <strong style="font-size:15px;color:var(--navy)">Affiliate Growth Highlights</strong>
            <span class="pill-ok">Live Partner Tier</span>
          </div>
          <div class="aud-row">
            <div><strong>AI Smartlink EPC Lift</strong><span>Auto-routes traffic by GEO &amp; device</span></div>
            <span class="aud-val">+34.8%</span>
          </div>
          <div class="aud-row">
            <div><strong>Weekly Settlement Speed</strong><span>Crypto &amp; global wire rails</span></div>
            <span class="aud-val">Net-7</span>
          </div>
          <div class="aud-row">
            <div><strong>Postback Delivery Rate</strong><span>Automatic retry queue enabled</span></div>
            <span class="aud-val">99.98%</span>
          </div>
          <div class="aud-row">
            <div><strong>Dedicated Account Manager</strong><span>Direct Telegram &amp; priority support</span></div>
            <span class="aud-val">24/7</span>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- 9B. FOR ADVERTISERS SECTION -->
  <section class="section section-subtle" id="advertisers">
    <div class="container split-grid reverse">
      <div class="reveal">
        <span class="sec-eyebrow" style="background:var(--emerald-soft);color:var(--emerald-dark)">For Advertisers</span>
        <h2 style="font-size:clamp(28px,3.4vw,40px);font-weight:800;line-height:1.14;letter-spacing:-0.025em;color:var(--navy);margin-bottom:14px">
          Scale Your Campaigns With Performance Marketing.
        </h2>
        <p style="font-size:16px;color:var(--muted);line-height:1.72">
          Acquire verified customers globally while paying strictly for measurable results—backed by automated compliance and fraud intelligence.
        </p>

        <div class="check-stack">
          <div class="check-row"><span class="check-ico emerald">&#10003;</span><span><strong>Quality Vetted Traffic</strong> &mdash; Curated network of 10,000+ reviewed media buyers and publishers.</span></div>
          <div class="check-row"><span class="check-ico emerald">&#10003;</span><span><strong>Global Reach</strong> &mdash; Launch localized acquisition across 150+ countries with granular targeting.</span></div>
          <div class="check-row"><span class="check-ico emerald">&#10003;</span><span><strong>Proactive Fraud Prevention</strong> &mdash; Real-time bot, proxy, VPN, and click-injection blocking.</span></div>
          <div class="check-row"><span class="check-ico emerald">&#10003;</span><span><strong>Performance-Based ROI</strong> &mdash; Flexible CPA, CPL, and RevShare models with strict daily cap controls.</span></div>
        </div>

        <a href="/register?role=advertiser" class="btn btn-secondary btn-lg">Become an Advertiser &rarr;</a>
      </div>

      <div class="split-visual reveal">
        <div class="audience-card">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
            <strong style="font-size:15px;color:var(--navy)">Advertiser Protection Suite</strong>
            <span class="pill-ok">Shield Active</span>
          </div>
          <div class="aud-row">
            <div><strong>Verified Clean Traffic</strong><span>Automated IP &amp; device telemetry</span></div>
            <span class="aud-val emerald">99.4%</span>
          </div>
          <div class="aud-row">
            <div><strong>Granular Cap Control</strong><span>Daily, monthly &amp; GEO overflow rules</span></div>
            <span class="aud-val emerald">Real-Time</span>
          </div>
          <div class="aud-row">
            <div><strong>Global Market Access</strong><span>Tier 1, EU, LATAM &amp; APAC</span></div>
            <span class="aud-val emerald">150+ GEOs</span>
          </div>
          <div class="aud-row">
            <div><strong>Transparent Wallet Billing</strong><span>Automated reconciliation &amp; invoices</span></div>
            <span class="aud-val emerald">100% Clear</span>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- 10. TESTIMONIALS -->
  <section class="section">
    <div class="container">
      <div class="sec-head center reveal">
        <span class="sec-eyebrow">Testimonials</span>
        <h2>Trusted by Affiliates and Advertisers Worldwide</h2>
        <p>Hear directly from performance marketers and acquisition leaders growing their revenue on <?= htmlspecialchars($siteName) ?>.</p>
      </div>

      <div class="testi-grid">
        <blockquote class="testi-card reveal">
          <div>
            <div class="stars" aria-label="5 out of 5 stars">&#9733;&#9733;&#9733;&#9733;&#9733;</div>
            <p class="testi-quote">"Moving our Tier-1 Finance and Software campaigns to <?= htmlspecialchars($siteName) ?> increased our net EPC by 31%. The real-time tracking is rock solid and weekly USDT payouts arrive like clockwork."</p>
          </div>
          <div class="testi-user">
            <span class="avatar" style="background:linear-gradient(135deg,#2563eb,#6366f1)">MV</span>
            <div>
              <div class="testi-name">Marcus Lindqvist</div>
              <div class="testi-role">Head of Media Buying, NordScale</div>
            </div>
          </div>
        </blockquote>

        <blockquote class="testi-card reveal">
          <div>
            <div class="stars" aria-label="5 out of 5 stars">&#9733;&#9733;&#9733;&#9733;&#9733;</div>
            <p class="testi-quote">"The dashboard feels like Stripe for affiliate marketing. Clean SubID reporting, instant S2S postbacks, and an account manager who proactively negotiates private payout bumps for our team."</p>
          </div>
          <div class="testi-user">
            <span class="avatar" style="background:linear-gradient(135deg,#059669,#0ea5e9)">SK</span>
            <div>
              <div class="testi-name">Sophia Kensington</div>
              <div class="testi-role">Affiliate Director, PeakConvert UK</div>
            </div>
          </div>
        </blockquote>

        <blockquote class="testi-card reveal">
          <div>
            <div class="stars" aria-label="5 out of 5 stars">&#9733;&#9733;&#9733;&#9733;&#9733;</div>
            <p class="testi-quote">"As an advertiser, traffic quality is everything. <?= htmlspecialchars($siteName) ?>'s fraud shield filtered out low-intent clicks automatically and helped us scale clean EU signups by 3x."</p>
          </div>
          <div class="testi-user">
            <span class="avatar" style="background:linear-gradient(135deg,#0f172a,#2563eb)">DR</span>
            <div>
              <div class="testi-name">Daniel Richter</div>
              <div class="testi-role">VP of Growth, FinEdge Europe</div>
            </div>
          </div>
        </blockquote>
      </div>
    </div>
  </section>

  <!-- 11. FAQ SECTION -->
  <section class="section section-subtle" id="resources">
    <div class="container">
      <div class="sec-head center reveal">
        <span class="sec-eyebrow">Resources &amp; FAQ</span>
        <h2>Frequently Asked Questions</h2>
        <p>Everything you need to know about joining, promoting offers, payouts, and advertising on <?= htmlspecialchars($siteName) ?>.</p>
      </div>

      <div class="faq-list">
        <details class="faq-item reveal" name="faq" open>
          <summary>What is affiliate marketing? <span class="faq-plus" aria-hidden="true">+</span></summary>
          <div class="faq-ans">Affiliate marketing is a performance-based partnership model where publishers (affiliates) promote products or services using unique tracking links and earn a commission for every verified lead, signup, or sale generated.</div>
        </details>

        <details class="faq-item reveal" name="faq">
          <summary>How can I join? <span class="faq-plus" aria-hidden="true">+</span></summary>
          <div class="faq-ans">Click "Join as Affiliate" at the top of the page, complete the short registration form with your traffic details, and our onboarding team will review and approve your account within 24 hours.</div>
        </details>

        <details class="faq-item reveal" name="faq">
          <summary>Is registration free? <span class="faq-plus" aria-hidden="true">+</span></summary>
          <div class="faq-ans">Yes, creating an affiliate account on <?= htmlspecialchars($siteName) ?> is 100% free with no setup fees, monthly charges, or hidden platform costs.</div>
        </details>

        <details class="faq-item reveal" name="faq">
          <summary>How do I get paid? <span class="faq-plus" aria-hidden="true">+</span></summary>
          <div class="faq-ans">Once your approved commissions reach the minimum payout threshold, you can request a withdrawal directly from your dashboard. Payments are processed reliably on weekly or bi-weekly schedules with full invoice history.</div>
        </details>

        <details class="faq-item reveal" name="faq">
          <summary>What payment methods are supported? <span class="faq-plus" aria-hidden="true">+</span></summary>
          <div class="faq-ans">We support USDT (TRC-20 &amp; ERC-20), International Bank Wire (SWIFT/SEPA), Wise, PayPal, Payoneer, and Paxum so partners worldwide can withdraw effortlessly.</div>
        </details>

        <details class="faq-item reveal" name="faq">
          <summary>How can advertisers promote their offers? <span class="faq-plus" aria-hidden="true">+</span></summary>
          <div class="faq-ans">Advertisers can sign up via "Become an Advertiser", fund their campaign wallet, configure GEO/device targeting and daily caps, and connect S2S postbacks to immediately reach our vetted publisher network.</div>
        </details>
      </div>
    </div>
  </section>

  <!-- 12. FINAL CTA SECTION -->
  <section class="cta-section">
    <div class="container">
      <div class="cta-banner reveal">
        <h2>Ready to Grow With Us?</h2>
        <p>Join a growing performance marketing community and unlock new opportunities today.</p>
        <div class="cta-btns">
          <a href="/register" class="btn btn-white btn-lg">Join as Affiliate &rarr;</a>
          <a href="/register?role=advertiser" class="btn btn-glass btn-lg">Get Started as Advertiser</a>
        </div>
      </div>
    </div>
  </section>
</main>

<!-- 13. FOOTER -->
<footer id="contact">
  <div class="container">
    <div class="footer-grid">
      <div>
        <a href="#home" class="brand">
          <?php if ($navLogo): ?>
            <img src="<?= htmlspecialchars($navLogo) ?>" alt="<?= htmlspecialchars($siteName) ?>" style="max-height:36px;width:auto">
          <?php else: ?>
            <span class="brand-badge" aria-hidden="true"><?= htmlspecialchars(strtoupper(substr($siteName, 0, 1))) ?></span>
            <span class="brand-text"><?= htmlspecialchars($siteName) ?></span>
          <?php endif; ?>
        </a>
        <p class="footer-desc"><?= htmlspecialchars($footerDesc) ?></p>
        <div class="social-links">
          <a href="<?= htmlspecialchars($footerSocialTg) ?>" target="_blank" rel="noopener noreferrer" class="soc" title="Telegram" aria-label="Telegram"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg></a>
          <a href="<?= htmlspecialchars($footerSocialLi) ?>" class="soc" title="LinkedIn" aria-label="LinkedIn"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 8a6 6 0 016 6v7h-4v-7a2 2 0 00-2-2 2 2 0 00-2 2v7h-4v-7a6 6 0 016-6z"/><rect x="2" y="9" width="4" height="12"/><circle cx="4" cy="4" r="2"/></svg></a>
          <a href="<?= htmlspecialchars($footerSocialTw) ?>" class="soc" title="X / Twitter" aria-label="Twitter"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4l16 16M20 4L4 20"/></svg></a>
          <a href="<?= htmlspecialchars($footerSocialFb) ?>" class="soc" title="Facebook" aria-label="Facebook"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 2h-3a5 5 0 00-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 011-1h3z"/></svg></a>
        </div>
      </div>

      <div>
        <h4>Quick Navigation</h4>
        <ul class="f-list">
          <li><a href="#home">Home</a></li>
          <li><a href="#marketplace">Marketplace</a></li>
          <li><a href="#about">About Us</a></li>
          <li><a href="#resources">FAQ &amp; Resources</a></li>
          <li><a href="/login">Partner Login</a></li>
        </ul>
      </div>

      <div>
        <h4>Affiliate Resources</h4>
        <ul class="f-list">
          <li><a href="/register">Join as Affiliate</a></li>
          <li><a href="#affiliates">Affiliate Benefits</a></li>
          <li><a href="/affiliate-agreement">Affiliate Agreement</a></li>
          <li><a href="/dashboard-disclaimers">Dashboard Disclaimers</a></li>
          <li><a href="/refund-payment-policy">Payment Policy</a></li>
        </ul>
      </div>

      <div>
        <h4>Advertiser Resources</h4>
        <ul class="f-list">
          <li><a href="/register?role=advertiser">Become an Advertiser</a></li>
          <li><a href="#advertisers">Campaign Solutions</a></li>
          <li><a href="/anti-fraud-policy">Anti-Fraud Policy</a></li>
          <li><a href="/gdpr-compliance-policy">GDPR Compliance</a></li>
          <li><a href="/cookie-policy">Cookie Policy</a></li>
        </ul>
      </div>

      <div>
        <h4>Contact Information</h4>
        <ul class="f-list">
          <li><a href="mailto:<?= htmlspecialchars($footerEmail) ?>"><?= htmlspecialchars($footerEmail) ?></a></li>
          <li><a href="https://t.me/<?= htmlspecialchars(ltrim($footerTelegram, '@')) ?>" target="_blank" rel="noopener noreferrer">Telegram: <?= htmlspecialchars($footerTelegram) ?></a></li>
          <?php if ($footerLocation): ?><li><span><?= htmlspecialchars($footerLocation) ?></span></li><?php endif; ?>
        </ul>
      </div>
    </div>

    <div class="footer-bottom">
      <p class="copy">&copy; <?= date('Y') ?> <?= htmlspecialchars($siteName) ?>. <?= htmlspecialchars($footerCopyright) ?></p>
      <div class="legal-links">
        <a href="/privacy-policy">Privacy Policy</a>
        <a href="/terms-of-service">Terms &amp; Conditions</a>
        <a href="/anti-fraud-policy">Anti-Fraud</a>
        <a href="/gdpr-compliance-policy">GDPR</a>
      </div>
    </div>
  </div>
</footer>

<!-- Offer Details Modal -->
<dialog class="offer-dialog" id="offerDialog" aria-labelledby="dlgTitle">
  <div class="dlg-head">
    <div>
      <span class="sec-eyebrow" id="dlgCat" style="margin-bottom:6px">Category</span>
      <h3 id="dlgTitle" style="font-size:20px;font-weight:800;color:var(--navy)">Offer Title</h3>
    </div>
    <button type="button" class="dlg-close" id="dlgClose" aria-label="Close details">&times;</button>
  </div>
  <p id="dlgDesc" style="font-size:14.5px;color:var(--muted);line-height:1.68"></p>
  <div class="dlg-grid">
    <div class="dlg-cell"><span>CPA Payout</span><strong id="dlgPayout" style="color:var(--emerald-dark)">$0.00</strong></div>
    <div class="dlg-cell"><span>Conversion Type</span><strong id="dlgType">SOI</strong></div>
    <div class="dlg-cell"><span>GEO Targeting</span><strong id="dlgGeo">Global</strong></div>
    <div class="dlg-cell"><span>Avg. Conv. Rate</span><strong id="dlgCr">5.0%</strong></div>
  </div>
  <div style="display:flex;gap:10px;justify-content:flex-end">
    <button type="button" class="btn btn-secondary" id="dlgCancel">Close</button>
    <a href="/register" class="btn btn-primary">Promote This Offer &rarr;</a>
  </div>
</dialog>

<script>
(function () {
  var navbar = document.getElementById('navbar');
  var menuBtn = document.getElementById('menuBtn');

  window.addEventListener('scroll', function () {
    if (window.scrollY > 14) navbar.classList.add('scrolled');
    else navbar.classList.remove('scrolled');
  }, { passive: true });

  if (menuBtn) {
    menuBtn.addEventListener('click', function () {
      var open = navbar.classList.toggle('open');
      menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.querySelectorAll('#mobileDrawer a').forEach(function (a) {
      a.addEventListener('click', function () {
        navbar.classList.remove('open');
        menuBtn.setAttribute('aria-expanded', 'false');
      });
    });
  }

  // Marketplace Category Filter
  var catBtns = document.querySelectorAll('.cat-btn');
  var offerCards = document.querySelectorAll('#offersGrid .offer-card');
  catBtns.forEach(function (btn) {
    btn.addEventListener('click', function () {
      var cat = btn.getAttribute('data-cat');
      catBtns.forEach(function (b) { b.classList.toggle('active', b === btn); });
      offerCards.forEach(function (card) {
        card.hidden = !(cat === 'All' || card.getAttribute('data-category') === cat);
      });
    });
  });

  // Offer Details Native Modal
  var dialog = document.getElementById('offerDialog');
  if (dialog && typeof dialog.showModal === 'function') {
    document.querySelectorAll('.offer-detail-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.getElementById('dlgTitle').textContent = btn.dataset.name;
        document.getElementById('dlgCat').textContent = btn.dataset.category;
        document.getElementById('dlgDesc').textContent = btn.dataset.desc;
        document.getElementById('dlgPayout').textContent = btn.dataset.payout;
        document.getElementById('dlgType').textContent = btn.dataset.type;
        document.getElementById('dlgGeo').textContent = btn.dataset.geo;
        document.getElementById('dlgCr').textContent = btn.dataset.cr;
        dialog.showModal();
      });
    });
    var closeDlg = function () { dialog.close(); };
    document.getElementById('dlgClose').addEventListener('click', closeDlg);
    document.getElementById('dlgCancel').addEventListener('click', closeDlg);
    dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); });
  }

  var allowMotion = window.matchMedia('(prefers-reduced-motion: no-preference)').matches;
  var finePointer = window.matchMedia('(pointer: fine)').matches;

  // Subtle 3D Hero Dashboard Tilt
  var heroVisual = document.getElementById('heroVisual');
  var heroDash = document.getElementById('heroDash');
  if (allowMotion && finePointer && heroVisual && heroDash) {
    heroVisual.addEventListener('mousemove', function (e) {
      var r = heroVisual.getBoundingClientRect();
      var x = (e.clientX - r.left) / r.width;
      var y = (e.clientY - r.top) / r.height;
      heroDash.style.setProperty('--rx', ((0.5 - y) * 9).toFixed(2) + 'deg');
      heroDash.style.setProperty('--ry', ((x - 0.5) * 10).toFixed(2) + 'deg');
    });
    heroVisual.addEventListener('mouseleave', function () {
      heroDash.style.setProperty('--rx', '4deg');
      heroDash.style.setProperty('--ry', '-5deg');
    });
  }

  // Animated Number Counters
  if (allowMotion && 'IntersectionObserver' in window) {
    var counters = document.querySelectorAll('[data-counter]');
    var counterIO = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        var el = entry.target;
        var target = parseInt(el.getAttribute('data-counter'), 10);
        var suffix = el.getAttribute('data-suffix') || '';
        var start = performance.now();
        var duration = 1100;
        function tick(now) {
          var p = Math.min((now - start) / duration, 1);
          var eased = 1 - Math.pow(1 - p, 3);
          el.textContent = Math.round(target * eased).toLocaleString() + suffix;
          if (p < 1) requestAnimationFrame(tick);
        }
        requestAnimationFrame(tick);
        counterIO.unobserve(el);
      });
    }, { threshold: 0.35 });
    counters.forEach(function (c) { counterIO.observe(c); });
  }

  // Scroll-reveal fallback when native CSS scroll-driven animations are not supported
  if (allowMotion && !(window.CSS && CSS.supports('(animation-timeline: view()) and (animation-range: entry)'))) {
    var nodes = document.querySelectorAll('.reveal');
    if ('IntersectionObserver' in window) {
      var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
          if (en.isIntersecting) {
            en.target.classList.add('visible');
            io.unobserve(en.target);
          }
        });
      }, { threshold: 0.12 });
      nodes.forEach(function (n) {
        n.classList.add('reveal-fb');
        io.observe(n);
      });
    }
  }
})();
</script>
<?php if (class_exists('SeoManager')) SeoManager::renderFooter('/'); ?>
</body>
</html>
