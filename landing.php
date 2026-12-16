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
    $siteName      = setting('site_name', 'eliteali.com');
    $siteUrl       = defined('SITE_URL') ? SITE_URL : '';
    $logoPath      = setting('logo_path', '');
    $loginLogoPath = setting('login_logo_path', '');
    $faviconPath   = setting('favicon_path', '/assets/img/favicon.png?v=20261206');
    $landingTerms  = setting('landing_terms', setting('terms_and_conditions', ''));
    $landingPrivacy = setting('landing_privacy', '');
    // Resolve landing page theme from admin setting + user cookie
    $landingCookieTheme = in_array($_COOKIE['pref_theme'] ?? '', ['dark','light']) ? $_COOKIE['pref_theme'] : null;
    $landingGlobalDefault = in_array(setting('default_theme','dark'), ['dark','light']) ? setting('default_theme','dark') : 'dark';
    $landingTheme = $landingCookieTheme ?? $landingGlobalDefault;

    // Footer settings
    $footerDesc        = setting('footer_desc', 'Global performance & affiliate network. Connecting top advertisers with the world\'s best affiliates since 2023.');
    $footerCopyright   = setting('footer_copyright', 'EdgeSoft Ltd. All Rights Reserved. | ' . strtolower($siteName) . ' CPA Affiliate Network');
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
    $footerPlatformLinks  = parseFooterLinks(setting('footer_platform_links', "Sign Up|/register\nLogin|/login\nFeatures|#features\nHow It Works|#how-it-works\nPayments|#payments"));
    $footerVerticalsLinks = parseFooterLinks(setting('footer_verticals_links', "Dating CPA|#\nCasino iGaming|#\nFinance Offers|#\nSOI / DOI Flows|#\nNutra & Health|#"));
    // Calculate total paid to affiliates
    $paidSum = db()->query("SELECT SUM(amount) FROM payment_requests WHERE status='paid'")->fetchColumn() ?: 0;
    $totalPaidAff = floor(35000 + (float)$paidSum);
} else {
    $siteName = 'eliteali.com'; $siteUrl = ''; $logoPath = ''; $loginLogoPath = '';
    $totalPaidAff = 35000;
    $faviconPath = ''; $landingTerms = ''; $landingPrivacy = '';
    $landingTheme = 'dark'; // fallback when no config available
    $faviconPath = ''; $landingTerms = ''; $landingPrivacy = '';
    $footerDesc = 'Global performance & affiliate network. Connecting top advertisers with the world\'s best affiliates since 2023.';
    $footerCopyright = 'EdgeSoft Ltd. All Rights Reserved. | eliteali.com CPA Affiliate Network';
    $footerPoweredBy = '';
    $footerSocialTg = 'https://t.me/contotis'; $footerSocialLi = '#'; $footerSocialTw = '#'; $footerSocialFb = '#';
    $siteSlug = 'eliteali.com';
    $footerEmail = 'support@eliteali.com'; $footerTelegram = '@contotis'; $footerLocation = 'London, England';
    $footerPlatformLinks  = parseFooterLinks("Sign Up|/register\nLogin|/login\nFeatures|#features\nHow It Works|#how-it-works\nPayments|#payments");
    $footerVerticalsLinks = parseFooterLinks("Dating CPA|#\nCasino iGaming|#\nFinance Offers|#\nSOI / DOI Flows|#\nNutra & Health|#");
}
$navLogo = $loginLogoPath ?: $logoPath; // prefer login logo for landing nav

// Parse top campaigns from settings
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
$topCampaigns = parseLandingCampaigns(
    isset($siteName) ? setting('landing_top_campaigns', "Dating SOI — US | \$9.00 | active\nCasino CPA — EU | \$42.00 | active\nFinance CPL — UK | \$18.00 | pending") : "Dating SOI — US | \$9.00 | active\nCasino CPA — EU | \$42.00 | active\nFinance CPL — UK | \$18.00 | pending"
);
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= htmlspecialchars($landingTheme) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<?php if (class_exists('SeoManager')) SeoManager::renderHead('eliteali.com – Global Performance & Affiliate Network', $footerDesc ?? '', '/'); ?>
<?php if ($faviconPath): ?>
<link rel="icon" href="<?= htmlspecialchars($faviconPath) ?>">
<?php else: ?>
<link rel="icon" type="image/png" href="/assets/img/favicon.png?v=20261206">
<link rel="apple-touch-icon" href="/assets/img/favicon.png?v=20261206">
<?php endif; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
<noscript><style>[data-reveal]{opacity:1!important;transform:none!important}</style></noscript>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --p:#7c3aed;--pl:#a78bfa;--pd:#5b21b6;
  --cyan:#06b6d4;--green:#10b981;--orange:#f97316;--yellow:#f59e0b;--red:#ef4444;
  --bg:#06080f;--bg2:#0b0f1e;--bg3:#0f1428;
  --card:rgba(255,255,255,.03);--card2:rgba(255,255,255,.06);
  --border:rgba(255,255,255,.07);--border2:rgba(124,58,237,.25);
  --text:#f1f5f9;--muted:#64748b;--muted2:#94a3b8;
}
html{scroll-behavior:smooth}
body{font-family:'Inter',sans-serif;background:var(--bg);color:var(--text);line-height:1.6;overflow-x:hidden}
a{text-decoration:none}

/* ── NAV ── */
nav{position:fixed;top:0;left:0;right:0;z-index:999;height:68px;
    display:flex;align-items:center;padding:0 6%;gap:32px;
    background:rgba(6,8,15,.8);backdrop-filter:blur(20px);
    border-bottom:1px solid var(--border);transition:.3s}
nav.scrolled{box-shadow:0 8px 40px rgba(0,0,0,.5)}
.nav-logo{font-size:21px;font-weight:900;letter-spacing:-.5px;
  background:linear-gradient(135deg,#c4b5fd,#7c3aed 50%,#06b6d4);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;flex-shrink:0}
.nav-links{display:flex;align-items:center;gap:28px;list-style:none;margin:0 auto}
.nav-links a{color:var(--muted2);font-size:13.5px;font-weight:500;transition:.2s;position:relative}
.nav-links a::after{content:'';position:absolute;bottom:-2px;left:0;right:0;height:1px;background:var(--pl);transform:scaleX(0);transition:.2s}
.nav-links a:hover{color:#fff}
.nav-links a:hover::after{transform:scaleX(1)}
.nav-actions{display:flex;gap:8px;flex-shrink:0;align-items:center}
.btn{display:inline-flex;align-items:center;gap:7px;padding:10px 22px;border-radius:10px;
     font-size:13.5px;font-weight:600;border:none;cursor:pointer;transition:all .2s;white-space:nowrap}
.btn-ghost{background:transparent;border:1px solid var(--border);color:var(--muted2)}
.btn-ghost:hover{border-color:var(--pl);color:var(--pl)}
.btn-primary{background:linear-gradient(135deg,var(--p),#6d28d9);color:#fff;
  box-shadow:0 4px 20px rgba(124,58,237,.35)}
.btn-primary:hover{transform:translateY(-2px);box-shadow:0 8px 32px rgba(124,58,237,.5)}
.btn-lg{padding:14px 32px;font-size:15px;border-radius:12px}
.btn-dark{background:rgba(255,255,255,.07);border:1px solid var(--border);color:var(--muted2)}
.btn-dark:hover{background:rgba(255,255,255,.11);color:#fff;border-color:rgba(124,58,237,.3)}
.btn-cyan{background:linear-gradient(135deg,#0891b2,#06b6d4);color:#fff;
  box-shadow:0 4px 20px rgba(6,182,212,.3)}
.btn-cyan:hover{transform:translateY(-2px);box-shadow:0 8px 32px rgba(6,182,212,.45)}

/* ── HERO ── */
.hero{min-height:100vh;display:grid;grid-template-columns:1fr 1fr;align-items:center;
      padding:110px 6% 80px;gap:60px;position:relative;overflow:hidden;max-width:1400px;margin:0 auto}
.hero-orb{position:fixed;border-radius:50%;filter:blur(80px);pointer-events:none;z-index:0}
.orb1{width:600px;height:600px;background:rgba(124,58,237,.15);top:-100px;left:-100px}
.orb2{width:500px;height:500px;background:rgba(6,182,212,.08);bottom:-100px;right:-50px}
.orb3{width:300px;height:300px;background:rgba(124,58,237,.1);top:50%;right:35%;transform:translateY(-50%)}
.hero-left{position:relative;z-index:1}
.hero-badge{display:inline-flex;align-items:center;gap:8px;
  background:rgba(124,58,237,.1);border:1px solid rgba(124,58,237,.3);
  border-radius:24px;padding:5px 14px 5px 8px;font-size:12.5px;color:var(--pl);
  margin-bottom:28px;font-weight:500}
.badge-dot{width:7px;height:7px;background:var(--green);border-radius:50%;animation:pulse 2s infinite;flex-shrink:0}
@keyframes pulse{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.5;transform:scale(.8)}}
.hero h1{font-size:clamp(36px,4.5vw,64px);font-weight:900;line-height:1.08;
  letter-spacing:-2px;margin-bottom:24px}
.hero h1 .grad{background:linear-gradient(135deg,#c4b5fd 0%,#7c3aed 40%,#06b6d4 100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text}
.hero-sub{font-size:17px;color:var(--muted2);line-height:1.75;margin-bottom:36px;max-width:500px}
.hero-btns{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:48px}
.hero-trust{display:flex;align-items:center;gap:14px}
.trust-avatars{display:flex}
.trust-avatar{width:32px;height:32px;border-radius:50%;border:2px solid var(--bg);margin-left:-8px;
  display:flex;align-items:center;justify-content:center;font-weight:700;font-size:12px;color:#fff}
.trust-avatar:first-child{margin-left:0}
.trust-text{font-size:13px;color:var(--muted2)}
.trust-text strong{color:#fff}
.hero-stats-row{display:flex;gap:32px;margin-top:36px}
.h-stat{text-align:left}
.h-stat-num{font-size:26px;font-weight:900;background:linear-gradient(135deg,#fff,#a78bfa);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;display:block;line-height:1}
.h-stat-label{font-size:11px;color:var(--muted);margin-top:4px;font-weight:500;text-transform:uppercase;letter-spacing:.05em}
.h-stat-div{width:1px;background:var(--border);align-self:stretch}

/* ── HERO VISUAL (right side) ── */
.hero-visual{position:relative;z-index:1}
.dashboard-mockup{background:rgba(15,20,40,.9);border:1px solid rgba(124,58,237,.2);
  border-radius:20px;padding:20px;box-shadow:0 40px 80px rgba(0,0,0,.6),0 0 0 1px rgba(124,58,237,.1),
  inset 0 1px 0 rgba(255,255,255,.05);position:relative;overflow:hidden}
.dashboard-mockup::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;
  background:linear-gradient(90deg,transparent,rgba(124,58,237,.5),rgba(6,182,212,.3),transparent)}
.dm-titlebar{display:flex;align-items:center;gap:8px;margin-bottom:16px;padding-bottom:12px;
  border-bottom:1px solid var(--border)}
.dm-dot{width:10px;height:10px;border-radius:50%}
.dm-title{font-size:12px;color:var(--muted2);margin-left:8px;font-weight:500}
.dm-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:14px}
.dm-stat{background:rgba(255,255,255,.04);border:1px solid var(--border);border-radius:10px;padding:12px}
.dm-stat-label{font-size:10px;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:4px}
.dm-stat-num{font-size:18px;font-weight:800;color:#fff}
.dm-stat-num.green{color:var(--green)}
.dm-stat-num.purple{color:var(--pl)}
.dm-stat-num.cyan{color:var(--cyan)}
.dm-stat-change{font-size:10px;color:var(--green);margin-top:2px}
.dm-chart{background:rgba(255,255,255,.03);border:1px solid var(--border);border-radius:10px;
  padding:14px;margin-bottom:14px}
.dm-chart-title{font-size:11px;color:var(--muted2);font-weight:600;margin-bottom:12px;
  display:flex;justify-content:space-between}
.dm-chart-title span{color:var(--green);font-size:10px}
.dm-table{width:100%}
.dm-table-row{display:grid;grid-template-columns:1fr auto auto;gap:8px;align-items:center;
  padding:8px 0;border-bottom:1px solid rgba(255,255,255,.04);font-size:11px}
.dm-table-row:last-child{border:none}
.dm-table-name{color:var(--muted2)}
.dm-table-badge{padding:2px 8px;border-radius:20px;font-size:10px;font-weight:600}
.badge-active{background:rgba(16,185,129,.15);color:var(--green)}
.badge-pending{background:rgba(245,158,11,.15);color:var(--yellow)}
.dm-table-amount{color:#fff;font-weight:700}
/* Floating cards */
.float-card{position:absolute;background:rgba(15,20,40,.95);border:1px solid rgba(124,58,237,.3);
  border-radius:14px;padding:14px 18px;box-shadow:0 20px 60px rgba(0,0,0,.5);
  backdrop-filter:blur(16px);animation:float 6s ease-in-out infinite}
.float-card-2{animation-delay:-3s}
@keyframes float{0%,100%{transform:translateY(0)}50%{transform:translateY(-12px)}}
.fc-icon{font-size:20px;margin-bottom:6px}
.fc-label{font-size:10px;color:var(--muted);text-transform:uppercase;letter-spacing:.05em}
.fc-value{font-size:18px;font-weight:800;color:#fff}
.fc-value.green{color:var(--green)}
.fc-sub{font-size:10px;color:var(--green);margin-top:2px}

/* ── TICKER ── */
.ticker-section{overflow:hidden;padding:24px 0;border-top:1px solid var(--border);border-bottom:1px solid var(--border);
  background:rgba(124,58,237,.03)}
.ticker-track{display:flex;gap:48px;animation:ticker 25s linear infinite;width:max-content}
.ticker-track:hover{animation-play-state:paused}
@keyframes ticker{from{transform:translateX(0)}to{transform:translateX(-50%)}}
.ticker-item{display:flex;align-items:center;gap:10px;white-space:nowrap;
  font-size:14px;font-weight:600;color:var(--muted2);padding:0 8px}
.ticker-item span{font-size:20px}

/* ── STATS BAND ── */
.stats-band{padding:80px 6%;background:linear-gradient(135deg,rgba(124,58,237,.08),rgba(6,182,212,.04))}
.stats-band-inner{max-width:1200px;margin:0 auto;display:grid;
  grid-template-columns:repeat(5,1fr);gap:0;
  background:rgba(255,255,255,.03);border:1px solid var(--border);border-radius:20px;overflow:hidden}
.sband-item{padding:36px 28px;text-align:center;border-right:1px solid var(--border);position:relative}
.sband-item:last-child{border-right:none}
.sband-item::before{content:'';position:absolute;top:0;left:50%;transform:translateX(-50%);
  width:40px;height:2px;background:linear-gradient(90deg,var(--p),var(--cyan))}
.sband-num{font-size:40px;font-weight:900;background:linear-gradient(135deg,#fff 0%,#a78bfa 100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
  display:block;line-height:1;margin-bottom:8px}
.sband-label{font-size:13px;color:var(--muted2);font-weight:500}

/* ── SECTION BASE ── */
.section{padding:100px 6%}
.section-inner{max-width:1200px;margin:0 auto}
.section-head{margin-bottom:60px}
.section-head.center{text-align:center}
.section-head.center .section-sub{margin:0 auto}
.tag{display:inline-flex;align-items:center;gap:6px;background:rgba(124,58,237,.1);
  border:1px solid rgba(124,58,237,.2);color:var(--pl);border-radius:20px;
  padding:4px 14px;font-size:12px;font-weight:700;letter-spacing:.06em;
  text-transform:uppercase;margin-bottom:16px}
h2{font-size:clamp(28px,3.5vw,46px);font-weight:900;letter-spacing:-1.5px;line-height:1.1;margin-bottom:16px}
h2 .grad{background:linear-gradient(135deg,#a78bfa,#7c3aed 50%,#06b6d4);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text}
.section-sub{color:var(--muted2);font-size:17px;max-width:560px;line-height:1.75}

/* ── FEATURES ── */
.features-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:16px}
.feat-card{background:var(--card2);border:1px solid var(--border);border-radius:18px;
  padding:28px 24px;transition:.3s;position:relative;overflow:hidden;cursor:default}
.feat-card::after{content:'';position:absolute;inset:0;background:linear-gradient(135deg,rgba(124,58,237,.08),transparent);
  opacity:0;transition:.3s}
.feat-card:hover{border-color:rgba(124,58,237,.4);transform:translateY(-6px);
  box-shadow:0 24px 60px rgba(124,58,237,.15)}
.feat-card:hover::after{opacity:1}
.feat-icon{width:54px;height:54px;border-radius:14px;display:flex;align-items:center;
  justify-content:center;margin-bottom:20px;font-size:26px;position:relative;z-index:1;flex-shrink:0}
.feat-card h3{font-size:16px;font-weight:700;margin-bottom:10px;position:relative;z-index:1}
.feat-card p{font-size:13.5px;color:var(--muted2);line-height:1.65;position:relative;z-index:1}
.feat-arrow{display:inline-flex;align-items:center;gap:5px;margin-top:14px;
  font-size:12px;font-weight:600;color:var(--pl);opacity:0;transform:translateX(-6px);transition:.3s;
  position:relative;z-index:1}
.feat-card:hover .feat-arrow{opacity:1;transform:translateX(0)}

/* ── DASHBOARD SHOWCASE ── */
.showcase{padding:0 6% 100px}
.showcase-inner{max-width:1200px;margin:0 auto}
.showcase-wrap{background:linear-gradient(135deg,rgba(124,58,237,.1),rgba(6,182,212,.05));
  border:1px solid rgba(124,58,237,.2);border-radius:24px;padding:48px;position:relative;overflow:hidden}
.showcase-wrap::before{content:'';position:absolute;top:-60px;right:-60px;width:300px;height:300px;
  background:radial-gradient(circle,rgba(124,58,237,.2),transparent 70%)}
.showcase-grid{display:grid;grid-template-columns:1fr 1fr;gap:32px;align-items:center}
.showcase-text .tag{margin-bottom:20px}
.showcase-text h2{margin-bottom:16px}
.showcase-text .section-sub{margin-bottom:28px}
.showcase-list{display:flex;flex-direction:column;gap:14px}
.showcase-item{display:flex;align-items:flex-start;gap:12px}
.showcase-check{width:22px;height:22px;border-radius:50%;background:rgba(16,185,129,.15);
  border:1px solid rgba(16,185,129,.3);display:flex;align-items:center;justify-content:center;
  flex-shrink:0;margin-top:1px}
.showcase-item-text{font-size:14px;color:var(--muted2)}
.showcase-item-text strong{color:#fff}
/* Mini dashboard in showcase */
.mini-dash{background:rgba(6,8,15,.8);border:1px solid var(--border);border-radius:16px;
  padding:20px;position:relative}
.mini-dash::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;
  background:linear-gradient(90deg,transparent,var(--p),transparent)}
.mini-header{display:flex;align-items:center;justify-content:space-between;margin-bottom:16px}
.mini-title{font-size:13px;font-weight:700}
.mini-date{font-size:11px;color:var(--muted);background:rgba(255,255,255,.05);
  padding:3px 10px;border-radius:20px}
.mini-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-bottom:16px}
.mini-kpi{background:rgba(255,255,255,.04);border:1px solid var(--border);
  border-radius:10px;padding:12px 10px;text-align:center}
.mini-kpi-num{font-size:16px;font-weight:800;color:#fff;display:block}
.mini-kpi-lbl{font-size:10px;color:var(--muted);margin-top:2px}
/* SVG chart */
.chart-wrap{background:rgba(255,255,255,.03);border:1px solid var(--border);
  border-radius:10px;padding:14px;margin-bottom:14px}
.chart-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;font-size:11px}
.chart-head span{color:var(--muted2);font-weight:600}
.chart-head em{color:var(--green);font-style:normal}
.campaign-rows{display:flex;flex-direction:column;gap:8px}
.c-row{display:grid;grid-template-columns:1fr auto auto;gap:8px;align-items:center;
  padding:8px 10px;background:rgba(255,255,255,.03);border-radius:8px;font-size:11px}
.c-name{color:var(--muted2)}
.c-payout{font-weight:700;color:#fff}
.c-badge{padding:2px 8px;border-radius:20px;font-weight:600;font-size:10px}

/* ── SERVICES ── */
.services-grid{display:grid;grid-template-columns:1fr 1fr;gap:48px;align-items:center}
.service-item{margin-bottom:24px}
.service-item:last-child{margin-bottom:0}
.service-hdr{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px}
.service-name{font-size:14px;font-weight:600}
.service-pct{font-size:13px;font-weight:800;color:var(--pl)}
.service-bar{height:5px;background:rgba(255,255,255,.07);border-radius:99px;overflow:hidden}
.service-fill{height:100%;border-radius:99px;transition:width 1.5s ease}
.platform-card{background:var(--card2);border:1px solid var(--border);border-radius:18px;padding:28px;
  display:flex;flex-direction:column;gap:14px}
.plat-title{font-size:13px;font-weight:700;color:var(--muted2);text-transform:uppercase;
  letter-spacing:.06em;margin-bottom:4px}
.plat-stat{display:flex;align-items:center;gap:14px;padding:14px;
  background:rgba(255,255,255,.04);border:1px solid var(--border);border-radius:12px;transition:.2s}
.plat-stat:hover{border-color:rgba(124,58,237,.3);background:rgba(124,58,237,.05)}
.plat-stat-icon{width:40px;height:40px;border-radius:10px;display:flex;align-items:center;
  justify-content:center;font-size:18px;flex-shrink:0}
.plat-stat-num{font-size:20px;font-weight:800;color:#fff}
.plat-stat-lbl{font-size:11px;color:var(--muted);margin-top:1px}

/* ── HOW IT WORKS ── */
.steps-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:0;position:relative}
.steps-grid::before{content:'';position:absolute;top:40px;left:12%;right:12%;height:1px;
  background:linear-gradient(90deg,var(--p),var(--cyan));z-index:0}
.step{text-align:center;padding:0 20px;position:relative;z-index:1}
.step-num{width:80px;height:80px;border-radius:50%;
  background:linear-gradient(135deg,var(--p),#6d28d9);color:#fff;
  font-size:22px;font-weight:900;display:flex;align-items:center;justify-content:center;
  margin:0 auto 24px;box-shadow:0 8px 32px rgba(124,58,237,.4),0 0 0 6px rgba(124,58,237,.1);
  position:relative}
.step-num::after{content:'';position:absolute;inset:-4px;border-radius:50%;
  border:1px solid rgba(124,58,237,.3)}
.step-icon{font-size:28px;margin-bottom:6px;display:block}
.step h3{font-size:16px;font-weight:700;margin-bottom:10px}
.step p{font-size:13px;color:var(--muted2);line-height:1.65}

/* ── PAYMENTS ── */
.payments-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:14px}
.payment-card{background:var(--card2);border:1px solid var(--border);border-radius:16px;
  padding:24px 20px;text-align:center;transition:.3s;cursor:default}
.payment-card:hover{border-color:rgba(124,58,237,.4);transform:translateY(-4px);
  box-shadow:0 16px 40px rgba(124,58,237,.12)}
.payment-icon{font-size:32px;margin-bottom:12px;display:block}
.payment-name{font-size:14px;font-weight:700;color:#fff;margin-bottom:4px}
.payment-desc{font-size:11px;color:var(--muted)}
.payments-note{text-align:center;margin-top:24px;font-size:13px;color:var(--muted);
  display:flex;align-items:center;justify-content:center;gap:24px;flex-wrap:wrap}
.payments-note span{display:flex;align-items:center;gap:6px}
.payments-note svg{color:var(--green)}

/* ── TESTIMONIALS ── */
.testimonials-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:20px}
.testimonial{background:var(--card2);border:1px solid var(--border);border-radius:18px;
  padding:28px;transition:.3s;position:relative}
.testimonial:hover{border-color:rgba(124,58,237,.3);transform:translateY(-4px)}
.testimonial::before{content:'"';position:absolute;top:20px;right:24px;font-size:60px;
  color:rgba(124,58,237,.15);font-family:Georgia,serif;line-height:1}
.t-stars{margin-bottom:14px}
.t-star{color:#fbbf24;font-size:14px}
.t-text{font-size:14px;color:var(--muted2);line-height:1.75;margin-bottom:20px}
.t-author{display:flex;align-items:center;gap:12px}
.t-avatar{width:42px;height:42px;border-radius:50%;
  display:flex;align-items:center;justify-content:center;
  font-weight:800;font-size:16px;color:#fff;flex-shrink:0}
.t-name{font-size:14px;font-weight:700;color:#fff}
.t-role{font-size:12px;color:var(--muted)}
.t-earnings{display:flex;align-items:center;gap:6px;margin-top:6px;
  font-size:12px;color:var(--green);font-weight:600}

/* ── CTA ── */
.cta-section{padding:0 6% 100px}
.cta-box{max-width:1200px;margin:0 auto;
  background:linear-gradient(135deg,rgba(124,58,237,.15) 0%,rgba(6,182,212,.08) 100%);
  border:1px solid rgba(124,58,237,.25);border-radius:28px;
  padding:80px 60px;text-align:center;position:relative;overflow:hidden}
.cta-box::before{content:'';position:absolute;top:-100px;left:50%;transform:translateX(-50%);
  width:500px;height:500px;background:radial-gradient(circle,rgba(124,58,237,.18),transparent 70%)}
.cta-box::after{content:'';position:absolute;bottom:-60px;right:-60px;width:250px;height:250px;
  background:radial-gradient(circle,rgba(6,182,212,.1),transparent 70%)}
.cta-box h2{font-size:clamp(30px,4vw,54px);margin-bottom:16px;position:relative;z-index:1}
.cta-box p{color:var(--muted2);font-size:17px;max-width:500px;margin:0 auto 40px;
  position:relative;z-index:1}
.cta-btns{display:flex;gap:14px;justify-content:center;flex-wrap:wrap;position:relative;z-index:1}
.cta-perks{display:flex;gap:32px;justify-content:center;flex-wrap:wrap;
  margin-top:32px;position:relative;z-index:1}
.cta-perk{display:flex;align-items:center;gap:6px;font-size:13px;color:var(--muted2)}
.cta-perk svg{color:var(--green);flex-shrink:0}

/* ── FOOTER ── */
footer{padding:72px 6% 32px;border-top:1px solid var(--border)}
.footer-grid{display:grid;grid-template-columns:1.8fr 1fr 1fr 1fr;gap:48px;
  max-width:1200px;margin:0 auto 48px}
.footer-logo{font-size:22px;font-weight:900;letter-spacing:-.5px;
  background:linear-gradient(135deg,#c4b5fd,#7c3aed);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
  display:inline-block;margin-bottom:14px}
.footer-desc{color:var(--muted);font-size:14px;line-height:1.75;max-width:280px;margin-bottom:24px}
.social-links{display:flex;gap:8px}
.social-link{width:38px;height:38px;border-radius:10px;border:1px solid var(--border);
  background:var(--card2);display:flex;align-items:center;justify-content:center;
  color:var(--muted2);font-size:14px;font-weight:700;transition:.2s}
.social-link:hover{border-color:var(--p);color:var(--pl);background:rgba(124,58,237,.1)}
.footer-col h4{font-size:12px;font-weight:700;color:var(--muted2);margin-bottom:18px;
  letter-spacing:.06em;text-transform:uppercase}
.footer-links{list-style:none;display:flex;flex-direction:column;gap:10px}
.footer-links a{color:var(--muted);font-size:14px;transition:.2s}
.footer-links a:hover{color:var(--pl)}
.footer-bottom{border-top:1px solid var(--border);padding-top:28px;
  display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:16px;
  max-width:1200px;margin:0 auto}
.footer-bottom p{font-size:13px;color:var(--muted)}

/* ── MOBILE ── */
.ham{display:none;flex-direction:column;gap:5px;background:none;border:none;cursor:pointer;padding:4px}
.ham span{width:22px;height:2px;background:var(--text);border-radius:1px;display:block;transition:.3s}

/* ── Tablet & smaller desktops (≤1024px) ── */
@media(max-width:1024px){
  nav{padding:0 4%;gap:18px}
  .hero{grid-template-columns:1fr;text-align:center;gap:48px;padding:96px 5% 64px}
  .hero-visual{order:-1;max-width:600px;margin:0 auto;width:100%}
  .hero-sub{margin:0 auto 36px}
  .hero-btns{justify-content:center}
  .hero-trust{justify-content:center;flex-wrap:wrap}
  .hero-stats-row{justify-content:center;flex-wrap:wrap;gap:20px}
  .features-grid{grid-template-columns:repeat(2,1fr)}
  .steps-grid{grid-template-columns:repeat(2,1fr);gap:40px 16px}
  .steps-grid::before{display:none}
  .services-grid,
  #services .section-inner > div{grid-template-columns:1fr !important;gap:40px !important}
  .stats-band-inner{grid-template-columns:repeat(3,1fr)}
  .sband-item:nth-child(3){border-right:none}
  .sband-item:nth-child(4),
  .sband-item:nth-child(5){border-top:1px solid var(--border)}
  .footer-grid{grid-template-columns:1fr 1fr;gap:40px}
  .showcase-grid{grid-template-columns:1fr;gap:24px}
  .showcase-wrap{padding:32px}
  .float-card{display:none}
  .section{padding:80px 5%}
  .cta-section,.showcase{padding-left:5%;padding-right:5%}
}

/* ── Phones (≤768px) ── */
@media(max-width:768px){
  nav{padding:0 5%;gap:12px;height:62px}
  .nav-links{display:none}
  .ham{display:flex}
  .nav-actions .btn{padding:8px 14px;font-size:12px}
  .nav-actions .btn-ghost{display:none}
  .hero{padding:90px 5% 56px;gap:36px}
  .hero h1{letter-spacing:-1px}
  .hero-sub{font-size:15.5px}
  .hero-btns{gap:10px}
  .hero-btns .btn{flex:1 1 auto;justify-content:center;min-width:140px}
  .hero-stats-row{gap:16px}
  .hero-stats-row .h-stat-div{display:none}
  .h-stat{flex:1 1 calc(50% - 16px);min-width:120px}
  .h-stat-num{font-size:22px}
  .dashboard-mockup{padding:14px;border-radius:14px}
  .dm-stats{grid-template-columns:repeat(3,1fr);gap:6px}
  .dm-stat{padding:9px}
  .dm-stat-num{font-size:15px}
  .dm-stat-label{font-size:9px}
  .dm-stat-change{font-size:9px}
  .features-grid{grid-template-columns:1fr;gap:14px}
  .testimonials-grid{grid-template-columns:1fr;gap:16px}
  .payments-grid{grid-template-columns:repeat(2,1fr)}
  .steps-grid{grid-template-columns:1fr;gap:32px}
  .step-num{width:64px;height:64px;font-size:18px;margin-bottom:18px}
  .cta-box{padding:48px 22px;border-radius:20px}
  .cta-btns{flex-direction:column;align-items:stretch}
  .cta-btns .btn{justify-content:center;width:100%}
  .cta-perks{gap:16px;flex-direction:column;align-items:center}
  .footer-grid{grid-template-columns:1fr;gap:32px;text-align:left}
  .footer-bottom{flex-direction:column;text-align:center}
  .section{padding:64px 5%}
  .section-head{margin-bottom:40px;text-align:center}
  .section-head .section-sub{margin-left:auto;margin-right:auto}
  .stats-band{padding:60px 5%}
  .stats-band-inner{grid-template-columns:1fr 1fr;border-radius:16px}
  .sband-item{padding:24px 16px}
  .sband-num{font-size:28px}
  .sband-label{font-size:12px}
  .sband-item:nth-child(2n){border-right:none}
  .sband-item:nth-child(n+3){border-top:1px solid var(--border)}
  .ticker-track{gap:32px;animation-duration:35s}
  .ticker-item{font-size:12.5px}
  .ticker-item span:first-child{font-size:18px}
  .showcase-wrap{padding:24px 18px;border-radius:18px}
  .platform-card{padding:20px}
  footer{padding:56px 5% 24px}
}

/* ── Small phones (≤480px) ── */
@media(max-width:480px){
  html{font-size:15px}
  nav{padding:0 4%;gap:8px}
  .nav-logo{font-size:18px}
  .nav-actions .btn{padding:7px 12px;font-size:11.5px;border-radius:8px}
  .hero{padding:84px 5% 48px}
  .hero h1{font-size:clamp(28px,8vw,40px);letter-spacing:-.6px;margin-bottom:18px}
  .hero-sub{font-size:14.5px;margin-bottom:28px}
  .hero-btns{flex-direction:column;align-items:stretch;width:100%}
  .hero-btns .btn{width:100%;justify-content:center}
  .hero-trust{flex-direction:column;gap:10px}
  .hero-stats-row{margin-top:28px;gap:14px}
  .h-stat{flex:1 1 calc(50% - 14px);text-align:center}
  .dashboard-mockup{padding:12px}
  .dm-titlebar{gap:5px}
  .dm-title{font-size:10.5px;margin-left:4px}
  .dm-stats{grid-template-columns:1fr 1fr;gap:6px}
  .dm-stat-num{font-size:14px}
  .dm-table-row{grid-template-columns:1fr auto;gap:6px}
  .dm-table-row .dm-table-badge{display:none}
  h2{font-size:clamp(24px,6.5vw,34px);letter-spacing:-1px}
  .section{padding:56px 5%}
  .section-head{margin-bottom:32px}
  .section-sub{font-size:14.5px}
  .features-grid{gap:12px}
  .feat-card{padding:22px 18px}
  .feat-card h3{font-size:15px}
  .feat-card p{font-size:13px}
  .payments-grid{grid-template-columns:1fr 1fr;gap:10px}
  .payment-card{padding:18px 14px}
  .payment-icon{font-size:26px;margin-bottom:8px}
  .payment-name{font-size:13px}
  .stats-band-inner{grid-template-columns:1fr;border-radius:14px}
  .sband-item{border-right:none !important;border-bottom:1px solid var(--border);padding:22px 16px}
  .sband-item:last-child{border-bottom:none}
  .sband-num{font-size:30px}
  .testimonial{padding:22px 18px}
  .cta-box{padding:40px 18px;border-radius:18px}
  .cta-box h2{font-size:clamp(24px,6.5vw,34px)}
  .cta-box p{font-size:14.5px;margin-bottom:28px}
  .cta-perk{font-size:12.5px}
  .mini-kpis{grid-template-columns:1fr 1fr;gap:6px}
  .step{padding:0 8px}
  .step h3{font-size:15px}
  .step p{font-size:12.5px}
  .ticker-section{padding:18px 0}
  .ticker-track{gap:24px}
  footer{padding:48px 5% 20px}
  .footer-col h4{margin-bottom:14px}
  .social-links{flex-wrap:wrap}
}

/* ── Ultra-small phones (≤375px) & overflow safety ── */
html,body{max-width:100%;overflow-x:clip}
.mobile-nav,.mob-drawer{max-height:100dvh;overflow-y:auto}
@media(max-width:375px){
  nav{padding:0 3.5%}
  .nav-logo{font-size:16.5px}
  .hero{padding:76px 4% 40px}
  .dm-stats,.payments-grid,.mini-kpis{grid-template-columns:1fr}
  .h-stat{flex:1 1 100%}
  .section{padding:44px 4%}
}

/* Open mobile nav drawer */
.nav-links.open{display:flex !important;flex-direction:column;position:absolute;top:100%;left:0;right:0;
  background:rgba(6,8,15,.97);padding:20px 6%;gap:16px;border-bottom:1px solid rgba(255,255,255,.07);
  margin:0;backdrop-filter:blur(20px);box-shadow:0 12px 32px rgba(0,0,0,.4)}
.nav-links.open li{width:100%}
.nav-links.open a{display:block;padding:8px 0;font-size:15px}
[data-theme="light"] .nav-links.open{background:rgba(240,242,248,.97);box-shadow:0 12px 32px rgba(0,0,0,.1)}

/* ── ANIMATIONS ── */
@keyframes fadeUp{from{opacity:0;transform:translateY(28px)}to{opacity:1;transform:translateY(0)}}
.fade-up{animation:fadeUp .7s ease both}
.d1{animation-delay:.1s}.d2{animation-delay:.2s}.d3{animation-delay:.3s}.d4{animation-delay:.45s}
[data-reveal]{opacity:0;transform:translateY(32px);transition:opacity .7s ease,transform .7s ease}
[data-reveal].visible{opacity:1;transform:translateY(0)}

/* Dark theme: force logos to white */
html:not([data-theme="light"]) .landing-logo-img { filter: brightness(0) invert(1); }

/* ══════════════════════════════════════════════
   LIGHT THEME — Full landing page overrides
   All hardcoded dark colors replaced with
   visible, high-contrast light equivalents.
══════════════════════════════════════════════ */
[data-theme="light"] {
  --p:#7c3aed;--pl:#6d28d9;--pd:#5b21b6;
  --cyan:#0891b2;--green:#059669;
  --bg:#f0f2f8;--bg2:#e8eaf2;--bg3:#f8fafc;
  --card:rgba(255,255,255,.9);--card2:#ffffff;
  --border:rgba(0,0,0,.1);--border2:rgba(124,58,237,.25);
  --text:#0f172a;--muted:#475569;--muted2:#334155;
}

/* ── Base & Body ── */
html[data-theme="light"],
[data-theme="light"] body { background:#f0f2f8 !important; color:#0f172a !important; }

/* ── Orbs — softer in light ── */
[data-theme="light"] .hero-orb { opacity:.25; }

/* ── Nav ── */
[data-theme="light"] nav {
  background:rgba(240,242,248,.92) !important;
  border-bottom-color:rgba(0,0,0,.1) !important;
  box-shadow:0 1px 12px rgba(0,0,0,.06);
}
[data-theme="light"] nav.scrolled { box-shadow:0 4px 24px rgba(0,0,0,.1) !important; }
[data-theme="light"] .nav-logo { color:#0f172a; }
/* Text logo gradient — keep purple in light */
[data-theme="light"] .nav-logo { background:linear-gradient(135deg,#6d28d9,#7c3aed 50%,#0891b2); -webkit-background-clip:text; -webkit-text-fill-color:transparent; background-clip:text; }
[data-theme="light"] .nav-links a { color:#475569 !important; }
[data-theme="light"] .nav-links a:hover { color:#0f172a !important; }
[data-theme="light"] .nav-links a::after { background:#7c3aed; }
[data-theme="light"] .ham span { background:#0f172a; }

/* ── Buttons ── */
[data-theme="light"] .btn-ghost { border-color:rgba(0,0,0,.2) !important; color:#334155 !important; background:rgba(255,255,255,.7); }
[data-theme="light"] .btn-ghost:hover { border-color:#7c3aed !important; color:#7c3aed !important; background:#fff; }
[data-theme="light"] .btn-dark { background:#ffffff !important; border:1px solid rgba(0,0,0,.15) !important; color:#334155 !important; box-shadow:0 1px 4px rgba(0,0,0,.06); }
[data-theme="light"] .btn-dark:hover { background:#f8fafc !important; color:#0f172a !important; border-color:rgba(124,58,237,.3) !important; }

/* ── Hero section ── */
[data-theme="light"] .hero-badge { background:rgba(124,58,237,.08) !important; border-color:rgba(124,58,237,.25) !important; color:#6d28d9; }
[data-theme="light"] .badge-dot { background:#059669; }
[data-theme="light"] h1 { color:#0f172a; }
[data-theme="light"] .hero-sub { color:#334155 !important; }
[data-theme="light"] .trust-text { color:#475569 !important; }
[data-theme="light"] .h-stat-num { background:linear-gradient(135deg,#1e293b,#6d28d9); -webkit-background-clip:text; -webkit-text-fill-color:transparent; background-clip:text; }
[data-theme="light"] .h-stat-label { color:#64748b !important; }
[data-theme="light"] .h-stat-div { background:rgba(0,0,0,.12); }
[data-theme="light"] .hero-stats-row { color:#0f172a; }

/* ── Dashboard mockup card ── */
[data-theme="light"] .dashboard-mockup {
  background:#ffffff !important;
  border-color:rgba(124,58,237,.15) !important;
  box-shadow:0 24px 64px rgba(0,0,0,.12), 0 0 0 1px rgba(124,58,237,.08) !important;
}
[data-theme="light"] .dashboard-mockup::before { background:linear-gradient(90deg,transparent,rgba(124,58,237,.3),rgba(6,182,212,.2),transparent); }
[data-theme="light"] .dm-titlebar { border-bottom-color:rgba(0,0,0,.08) !important; }
[data-theme="light"] .dm-title { color:#475569 !important; }
[data-theme="light"] .dm-stat { background:#f8fafc !important; border-color:rgba(0,0,0,.08) !important; }
[data-theme="light"] .dm-stat-label { color:#64748b !important; }
[data-theme="light"] .dm-stat-num { color:#0f172a !important; }
[data-theme="light"] .dm-stat-num.green { color:#059669 !important; }
[data-theme="light"] .dm-stat-num.purple { color:#7c3aed !important; }
[data-theme="light"] .dm-stat-num.cyan { color:#0891b2 !important; }
[data-theme="light"] .dm-stat-change { color:#059669 !important; }
[data-theme="light"] .dm-chart { background:#f8fafc !important; border-color:rgba(0,0,0,.08) !important; }
[data-theme="light"] .dm-chart-title span { color:#334155 !important; }
[data-theme="light"] .dm-table-row { border-bottom-color:rgba(0,0,0,.06) !important; }
[data-theme="light"] .dm-table-name { color:#475569 !important; }
[data-theme="light"] .dm-table-amount { color:#0f172a !important; }

/* ── Floating cards ── */
[data-theme="light"] .float-card {
  background:#ffffff !important;
  border-color:rgba(124,58,237,.2) !important;
  box-shadow:0 12px 40px rgba(0,0,0,.12) !important;
}
[data-theme="light"] .fc-label { color:#64748b !important; }
[data-theme="light"] .fc-value { color:#0f172a !important; }
[data-theme="light"] .fc-value.green { color:#059669 !important; }
[data-theme="light"] .fc-sub { color:#059669 !important; }

/* ── Ticker ── */
[data-theme="light"] .ticker-section {
  background:#e8eaf2 !important;
  border-top-color:rgba(0,0,0,.08) !important;
  border-bottom-color:rgba(0,0,0,.08) !important;
}
[data-theme="light"] .ticker-item { color:#334155 !important; }
[data-theme="light"] .ticker-item strong { color:#0f172a !important; }
[data-theme="light"] .ticker-item span { background:rgba(124,58,237,.1) !important; color:#6d28d9 !important; }

/* ── Stats band ── */
[data-theme="light"] .stats-band { background:linear-gradient(135deg,rgba(124,58,237,.06),rgba(6,182,212,.04)) !important; }
[data-theme="light"] .stats-band-inner {
  background:#ffffff !important;
  border-color:rgba(0,0,0,.09) !important;
  box-shadow:0 4px 24px rgba(0,0,0,.06);
}
[data-theme="light"] .sband-item { border-right-color:rgba(0,0,0,.08) !important; }
[data-theme="light"] .sband-num { background:linear-gradient(135deg,#0f172a 0%,#6d28d9 100%); -webkit-background-clip:text; -webkit-text-fill-color:transparent; background-clip:text; display:block; }
[data-theme="light"] .sband-label { color:#475569 !important; }
[data-theme="light"] .sband-item::before { background:linear-gradient(90deg,#7c3aed,#0891b2); }

/* ── Section headers ── */
[data-theme="light"] h2 { color:#0f172a; }
[data-theme="light"] .section-sub { color:#475569 !important; }
[data-theme="light"] .tag { background:rgba(124,58,237,.08) !important; border-color:rgba(124,58,237,.2) !important; color:#6d28d9 !important; }

/* ── Features ── */
[data-theme="light"] .features-grid { /* inherits section bg */ }
[data-theme="light"] .feat-card { background:#ffffff !important; border-color:rgba(0,0,0,.09) !important; box-shadow:0 2px 8px rgba(0,0,0,.04); }
[data-theme="light"] .feat-card:hover { border-color:rgba(124,58,237,.4) !important; box-shadow:0 16px 48px rgba(124,58,237,.12) !important; }
[data-theme="light"] .feat-card h3 { color:#0f172a !important; }
[data-theme="light"] .feat-card p { color:#475569 !important; }
[data-theme="light"] .feat-arrow { color:#7c3aed !important; }

/* ── Dashboard showcase ── */
[data-theme="light"] .showcase-wrap {
  background:linear-gradient(135deg,rgba(124,58,237,.07),rgba(6,182,212,.04)) !important;
  border-color:rgba(124,58,237,.18) !important;
}
[data-theme="light"] .mini-dash { background:#ffffff !important; border-color:rgba(0,0,0,.09) !important; }
[data-theme="light"] .mini-dash::before { background:linear-gradient(90deg,transparent,rgba(124,58,237,.35),transparent); }
[data-theme="light"] .mini-title { color:#0f172a !important; }
[data-theme="light"] .mini-date { color:#64748b !important; background:rgba(0,0,0,.05) !important; }
[data-theme="light"] .mini-kpi { background:#f8fafc !important; border-color:rgba(0,0,0,.08) !important; }
[data-theme="light"] .mini-kpi-num { color:#0f172a !important; }
[data-theme="light"] .mini-kpi-lbl { color:#64748b !important; }
[data-theme="light"] .chart-wrap { background:#f8fafc !important; border-color:rgba(0,0,0,.08) !important; }
[data-theme="light"] .chart-head span { color:#334155 !important; }
[data-theme="light"] .chart-head em { color:#059669 !important; }
[data-theme="light"] .c-row { background:#f1f5f9 !important; }
[data-theme="light"] .c-name { color:#475569 !important; }
[data-theme="light"] .c-payout { color:#0f172a !important; }
[data-theme="light"] .showcase-item-text { color:#475569 !important; }
[data-theme="light"] .showcase-item-text strong { color:#0f172a !important; }
[data-theme="light"] .showcase-check { background:rgba(5,150,105,.1) !important; border-color:rgba(5,150,105,.25) !important; }

/* ── Services ── */
[data-theme="light"] #services { background:#e8eaf2 !important; }
[data-theme="light"] .service-name { color:#0f172a !important; }
[data-theme="light"] .service-pct { color:#6d28d9 !important; }
[data-theme="light"] .service-bar { background:rgba(0,0,0,.1) !important; }
[data-theme="light"] .platform-card { background:#ffffff !important; border-color:rgba(0,0,0,.09) !important; box-shadow:0 2px 12px rgba(0,0,0,.06); }
[data-theme="light"] .plat-title { color:#64748b !important; }
[data-theme="light"] .plat-stat { background:#f8fafc !important; border-color:rgba(0,0,0,.08) !important; }
[data-theme="light"] .plat-stat:hover { border-color:rgba(124,58,237,.3) !important; background:rgba(124,58,237,.04) !important; }
[data-theme="light"] .plat-stat-num { color:#0f172a !important; }
[data-theme="light"] .plat-stat-lbl { color:#64748b !important; }

/* ── How It Works ── */
[data-theme="light"] .steps-grid::before { background:linear-gradient(90deg,#7c3aed,#0891b2); opacity:.3; }
[data-theme="light"] .step h3 { color:#0f172a !important; }
[data-theme="light"] .step p { color:#475569 !important; }

/* ── Payments ── */
[data-theme="light"] #payments { background:#e8eaf2 !important; }
[data-theme="light"] .payment-card { background:#ffffff !important; border-color:rgba(0,0,0,.09) !important; box-shadow:0 2px 8px rgba(0,0,0,.04); }
[data-theme="light"] .payment-card:hover { border-color:rgba(124,58,237,.4) !important; box-shadow:0 12px 32px rgba(124,58,237,.1) !important; }
[data-theme="light"] .payment-name { color:#0f172a !important; }
[data-theme="light"] .payment-desc { color:#64748b !important; }
[data-theme="light"] .payments-note { color:#475569 !important; }
[data-theme="light"] .payments-note svg { color:#059669 !important; }

/* ── Testimonials ── */
[data-theme="light"] .testimonial { background:#ffffff !important; border-color:rgba(0,0,0,.09) !important; box-shadow:0 2px 8px rgba(0,0,0,.04); }
[data-theme="light"] .testimonial:hover { border-color:rgba(124,58,237,.3) !important; box-shadow:0 12px 40px rgba(124,58,237,.1) !important; }
[data-theme="light"] .testimonial::before { color:rgba(124,58,237,.12) !important; }
[data-theme="light"] .t-text { color:#334155 !important; }
[data-theme="light"] .t-name { color:#0f172a !important; }
[data-theme="light"] .t-role { color:#64748b !important; }
[data-theme="light"] .t-earnings { color:#059669 !important; }

/* ── CTA ── */
[data-theme="light"] .cta-box { background:linear-gradient(135deg,rgba(124,58,237,.08),rgba(6,182,212,.05)) !important; border-color:rgba(124,58,237,.2) !important; box-shadow:0 8px 48px rgba(124,58,237,.08); }
[data-theme="light"] .cta-box h2 { color:#0f172a !important; }
[data-theme="light"] .cta-box p { color:#475569 !important; }
[data-theme="light"] .cta-perk { color:#475569 !important; }
[data-theme="light"] .cta-perk svg { color:#059669 !important; }

/* ── Footer ── */
[data-theme="light"] footer { background:#e8eaf2 !important; border-top-color:rgba(0,0,0,.1) !important; }
[data-theme="light"] .footer-logo { background:linear-gradient(135deg,#6d28d9,#7c3aed); -webkit-background-clip:text; -webkit-text-fill-color:transparent; background-clip:text; }
[data-theme="light"] .footer-desc { color:#475569 !important; }
[data-theme="light"] .footer-col h4 { color:#64748b !important; }
[data-theme="light"] .footer-links a { color:#475569 !important; }
[data-theme="light"] .footer-links a:hover { color:#7c3aed !important; }
[data-theme="light"] .social-link { background:#ffffff !important; border-color:rgba(0,0,0,.12) !important; color:#475569 !important; }
[data-theme="light"] .social-link:hover { border-color:#7c3aed !important; color:#7c3aed !important; background:rgba(124,58,237,.05) !important; }
[data-theme="light"] .footer-bottom { border-top-color:rgba(0,0,0,.1) !important; }
[data-theme="light"] .footer-bottom p { color:#64748b !important; }

/* ── Logo: no inversion in light mode ── */
[data-theme="light"] .nav-logo img,
[data-theme="light"] .footer img,
[data-theme="light"] .landing-logo-img { filter:none !important; }
</style>
</head>
<body class="theme-<?= htmlspecialchars($landingTheme) ?>">

<!-- ── ORBS ── -->
<div class="hero-orb orb1"></div>
<div class="hero-orb orb2"></div>
<div class="hero-orb orb3"></div>

<!-- ── NAV ── -->
<nav id="mainNav">
  <a href="/" class="nav-logo">
    <?php if ($navLogo): ?>
    <img src="<?= htmlspecialchars($navLogo) ?>" alt="<?= htmlspecialchars($siteName) ?>" style="max-height:38px;width:auto;display:block" class="landing-logo-img" id="landingNavLogo">
    <?php else: ?><?= htmlspecialchars($siteName) ?><?php endif; ?>
  </a>
  <ul class="nav-links" id="navLinks">
    <li><a href="#features">Features</a></li>
    <li><a href="#services">Services</a></li>
    <li><a href="#how-it-works">How It Works</a></li>
    <li><a href="#payments">Payments</a></li>
    <li><a href="#testimonials">Reviews</a></li>
    <li><a href="#contact">Contact</a></li>
    <li><a href="/terms-of-service">Terms</a></li>
  </ul>
  <div class="nav-actions">
    <a href="/login" class="btn btn-ghost">Login</a>
    <a href="/register" class="btn btn-primary">Join Now</a>
  </div>
  <button class="ham" id="hamBtn"><span></span><span></span><span></span></button>
</nav>

<!-- ── HERO ── -->
<div class="hero" id="hero-wrap" style="z-index:1">
  <!-- Left: Copy -->
  <div class="fade-up">
    <div class="hero-badge d1">
      <span class="badge-dot"></span>
      Now live — 300+ active offers worldwide
    </div>
    <h1>
      Global <span class="grad">Performance</span><br>&amp; Affiliate Network
    </h1>
    <p class="hero-sub d2">Global coverage, guaranteed high payouts, direct offers, and dedicated account managers — everything you need to scale your campaigns.</p>
    <div class="hero-btns d3">
      <a href="/register" class="btn btn-primary btn-lg">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        Join as Affiliate
      </a>
      <a href="/register?role=advertiser" class="btn btn-dark btn-lg">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 00-2-2h-4a2 2 0 00-2 2v16"/></svg>
        Join as Advertiser
      </a>
      <a href="/login" class="btn btn-ghost btn-lg">Sign In</a>
    </div>
    <!-- Trust signal -->
    <div class="hero-trust d4">
      <div class="trust-avatars">
        <?php foreach([['#7c3aed','M'],['#06b6d4','S'],['#10b981','A'],['#f97316','R'],['#ec4899','K']] as [$c,$l]): ?>
        <div class="trust-avatar" style="background:<?= $c ?>"><?= $l ?></div>
        <?php endforeach; ?>
      </div>
      <div class="trust-text">Trusted by <strong>5,000+ affiliates</strong> worldwide</div>
    </div>
    <!-- Stats row -->
    <div class="hero-stats-row d4" style="margin-top:40px">
      <div class="h-stat"><span class="h-stat-num" data-count="300">0</span><div class="h-stat-label">Live Offers</div></div>
      <div class="h-stat-div"></div>
      <div class="h-stat"><span class="h-stat-num">$9.00</span><div class="h-stat-label">Max SOI Payout</div></div>
      <div class="h-stat-div"></div>
      <div class="h-stat"><span class="h-stat-num">24/7</span><div class="h-stat-label">Support</div></div>
      <div class="h-stat-div"></div>
      <div class="h-stat"><span class="h-stat-num">100%</span><div class="h-stat-label">Tracking</div></div>
    </div>
  </div>

  <!-- Right: Dashboard Mockup -->
  <div class="fade-up d2" style="position:relative">
    <!-- Main dashboard card -->
    <div class="dashboard-mockup">
      <div class="dm-titlebar">
        <div class="dm-dot" style="background:#ef4444"></div>
        <div class="dm-dot" style="background:#f59e0b"></div>
        <div class="dm-dot" style="background:#10b981"></div>
        <span class="dm-title"><?= htmlspecialchars($siteName) ?> Dashboard</span>
        <span style="margin-left:auto;font-size:10px;color:var(--muted);background:rgba(16,185,129,.12);
          border:1px solid rgba(16,185,129,.2);padding:2px 8px;border-radius:20px;color:#10b981">● Live</span>
      </div>
      <!-- KPIs -->
      <!-- KPIs - Live auto-updating -->
      <div class="dm-stats">
        <div class="dm-stat">
          <div class="dm-stat-label">Today's Revenue</div>
          <div class="dm-stat-num green" id="hero-revenue">$18,247.50</div>
          <div class="dm-stat-change" id="hero-rev-change">&#8593; +23.4% vs yesterday</div>
        </div>
        <div class="dm-stat">
          <div class="dm-stat-label">Conversions</div>
          <div class="dm-stat-num purple" id="hero-convs">5,142</div>
          <div class="dm-stat-change" id="hero-convs-change">&#8593; +18 this hour</div>
        </div>
        <div class="dm-stat">
          <div class="dm-stat-label">Active Clicks</div>
          <div class="dm-stat-num cyan" id="hero-clicks">30,291</div>
          <div class="dm-stat-change" id="hero-clicks-change">&#8593; CR: 4.31%</div>
        </div>
      </div>
      <!-- SVG Revenue Chart (animated) -->
      <div class="dm-chart">
        <div class="dm-chart-title">
          <span>Revenue This Week</span>
          <span>Total: <strong style="color:#10b981" id="hero-chart-total">$48,218</strong></span>
        </div>
        <svg id="heroChartSvg" viewBox="0 0 340 80" fill="none" xmlns="http://www.w3.org/2000/svg" style="width:100%;height:80px">
          <defs>
            <linearGradient id="chartGrad" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stop-color="#7c3aed" stop-opacity=".4"/>
              <stop offset="100%" stop-color="#7c3aed" stop-opacity="0"/>
            </linearGradient>
            <linearGradient id="lineGrad" x1="0" y1="0" x2="1" y2="0">
              <stop offset="0%" stop-color="#a78bfa"/>
              <stop offset="100%" stop-color="#06b6d4"/>
            </linearGradient>
          </defs>
          <path id="heroChartArea" d="M0 65 L50 52 L100 45 L150 35 L200 28 L250 18 L300 10 L340 8 L340 80 L0 80 Z" fill="url(#chartGrad)"/>
          <path id="heroChartLine" d="M0 65 L50 52 L100 45 L150 35 L200 28 L250 18 L300 10 L340 8" stroke="url(#lineGrad)" stroke-width="2.5" stroke-linecap="round"/>
          <circle id="hcp1" cx="50" cy="52" r="3" fill="#a78bfa"/>
          <circle id="hcp2" cx="100" cy="45" r="3" fill="#a78bfa"/>
          <circle id="hcp3" cx="150" cy="35" r="3" fill="#a78bfa"/>
          <circle id="hcp4" cx="200" cy="28" r="3" fill="#a78bfa"/>
          <circle id="hcp5" cx="250" cy="18" r="3" fill="#06b6d4"/>
          <circle id="hcp6" cx="300" cy="10" r="3" fill="#06b6d4"/>
          <circle id="hcp7" cx="340" cy="8" r="4" fill="#10b981"/>
          <text x="0" y="78" fill="#64748b" font-size="8" font-family="Inter">Mon</text>
          <text x="44" y="78" fill="#64748b" font-size="8" font-family="Inter">Tue</text>
          <text x="94" y="78" fill="#64748b" font-size="8" font-family="Inter">Wed</text>
          <text x="144" y="78" fill="#64748b" font-size="8" font-family="Inter">Thu</text>
          <text x="194" y="78" fill="#64748b" font-size="8" font-family="Inter">Fri</text>
          <text x="244" y="78" fill="#64748b" font-size="8" font-family="Inter">Sat</text>
          <text x="294" y="78" fill="#64748b" font-size="8" font-family="Inter">Sun</text>
        </svg>
      </div>
      <!-- Top Campaigns (admin-managed) -->
      <div style="font-size:11px;color:var(--muted);font-weight:700;text-transform:uppercase;letter-spacing:.06em;margin-bottom:8px">Active Campaigns</div>
      <div class="dm-table">
        <?php foreach (array_slice($topCampaigns, 0, 3) as $tc): ?>
        <div class="dm-table-row">
          <span class="dm-table-name"><?= htmlspecialchars($tc['name']) ?></span>
          <span class="dm-table-badge badge-<?= $tc['status'] ?>"><?= $tc['status'] === 'active' ? 'Active' : 'Pending' ?></span>
          <span class="dm-table-amount"><?= htmlspecialchars($tc['payout']) ?></span>
        </div>
        <?php endforeach; if (empty($topCampaigns)): ?>
        <div class="dm-table-row"><span class="dm-table-name">Dating SOI — US</span><span class="dm-table-badge badge-active">Active</span><span class="dm-table-amount">$9.00</span></div>
        <?php endif; ?>
      </div>
    </div>
    <!-- Floating card 1: Payout -->
    <div class="float-card" style="bottom:-24px;left:-32px;min-width:150px">
      <div class="fc-icon" style="color:var(--green)"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg></div>
      <div class="fc-label">Weekly Payout</div>
      <div class="fc-value green">$2,140.00</div>
      <div class="fc-sub">↑ Processing soon</div>
    </div>
    <!-- Floating card 2: CR -->
    <div class="float-card float-card-2" style="top:-20px;right:-28px;min-width:140px">
      <div class="fc-icon" style="color:var(--cyan)"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg></div>
      <div class="fc-label">Conversion Rate</div>
      <div class="fc-value">4.31%</div>
      <div class="fc-sub" style="color:var(--cyan)">↑ +0.8% this week</div>
    </div>
  </div>
</div>

<!-- ── TICKER ── -->
<div class="ticker-section">
  <div class="ticker-track">
    <?php
    $tickers = [
      ['<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#ec4899" stroke-width="2"><path d="M20.84 4.61a5.5 5.5 0 00-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 00-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 000-7.78z"/></svg>','Dating CPA','$9.00/SOI'],
      ['<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#eab308" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>','Casino CPA','$42.00/CPA'],
      ['<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>','Nutra','$28.00/CPA'],
      ['<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>','Finance','$18.00/CPL'],
      ['<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#a855f7" stroke-width="2"><rect x="2" y="6" width="20" height="12" rx="4"/><line x1="6" y1="12" x2="10" y2="12"/><line x1="8" y1="10" x2="8" y2="14"/><circle cx="15" cy="11" r="1"/><circle cx="17" cy="13" r="1"/></svg>','iGaming','$35.00/CPA'],
      ['<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#06b6d4" stroke-width="2"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>','Mobile Apps','$3.20/CPI'],
      ['<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#f97316" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 014 10 15.3 15.3 0 01-4 10 15.3 15.3 0 01-4-10 15.3 15.3 0 014-10z"/></svg>','Global Smartlink','Auto-optimized'],
      ['<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#8b5cf6" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>','Real-Time S2S','Full tracking'],
      ['<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#22c55e" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg>','Weekly Payouts','On-time always'],
      ['<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>','Fraud Protection','Built-in'],
    ];
    // Double for seamless loop
    for ($i = 0; $i < 2; $i++):
      foreach ($tickers as [$icon,$name,$val]):
    ?>
    <div class="ticker-item">
      <span style="display:inline-flex;align-items:center"><?= $icon ?></span>
      <strong style="color:#fff"><?= $name ?></strong>
      <span style="color:var(--pl);font-size:12px;background:rgba(124,58,237,.1);padding:2px 8px;border-radius:20px"><?= $val ?></span>
    </div>
    <?php endforeach; endfor; ?>
  </div>
</div>

<!-- ── STATS BAND ── -->
<div class="stats-band" data-reveal>
  <div class="stats-band-inner">
    <div class="sband-item"><span class="sband-num" data-count="<?= $totalPaidAff ?>">$<?= number_format($totalPaidAff) ?>+</span><div class="sband-label">Paid to Affiliates</div></div>
    <div class="sband-item"><span class="sband-num" data-count="5000">5000K+</span><div class="sband-label">Active Affiliates</div></div>
    <div class="sband-item"><span class="sband-num" data-count="50">50+</span><div class="sband-label">Countries Covered</div></div>
    <div class="sband-item"><span class="sband-num">$42</span><div class="sband-label">Highest CPA Payout</div></div>
    <div class="sband-item"><span class="sband-num" data-count="98">98%</span><div class="sband-label">Satisfaction Rate</div></div>
  </div>
</div>

<!-- ── FEATURES ── -->
<section class="section" id="features" data-reveal>
  <div class="section-inner">
    <div class="section-head center">
      <div class="tag" style="display:inline-flex;align-items:center;gap:6px"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg> Why Choose Us</div>
      <h2>Everything You Need to <span class="grad">Scale</span></h2>
      <p class="section-sub">From top-converting offers to real-time analytics — we give affiliates and advertisers the edge they need to dominate.</p>
    </div>
    <div class="features-grid">
      <?php
      $features = [
        ['<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#ec4899" stroke-width="2"><path d="M20.84 4.61a5.5 5.5 0 00-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 00-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 000-7.78z"/></svg>','rgba(236,72,153,.12)','Dating CPA','High-converting dating offers with CPA rates up to $9.00. SOI & DOI flows across Tier 1–3 markets.'],
        ['<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#8b5cf6" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>','rgba(124,58,237,.12)','SOI Offers','Single Opt-In with payouts up to $9.00. Low friction, high volume — perfect for email and push traffic.'],
        ['<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#06b6d4" stroke-width="2"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>','rgba(6,182,212,.12)','Real-Time Stats','Instant clicks, conversions & revenue data. Custom postbacks, S2S tracking, full conversion funnel visibility.'],
        ['<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#eab308" stroke-width="2"><circle cx="12" cy="8" r="7"/><polyline points="8.21 13.89 7 23 12 20 17 23 15.79 13.88"/></svg>','rgba(234,179,8,.12)','Casino iGaming','Premium casino offers with CPA up to $42. Direct advertiser relationships for the best possible rates.'],
        ['<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg>','rgba(16,185,129,.12)','Fast Payouts','Weekly & bi-weekly cycles. Multiple methods with low $50 minimums. Never wait for your earnings.'],
        ['<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#f97316" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 014 10 15.3 15.3 0 01-4 10 15.3 15.3 0 01-4-10 15.3 15.3 0 014-10z"/></svg>','rgba(249,115,22,.12)','Global Reach','300+ offers spanning 50+ countries. Geo-targeted smartlinks route traffic to the highest-paying offer.'],
        ['<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#a855f7" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>','rgba(124,58,237,.12)','Fast Onboarding','Approved in under 24 hours. Your dedicated account manager helps you launch your first campaign today.'],
        ['<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#06b6d4" stroke-width="2"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg>','rgba(6,182,212,.12)','Global Smartlink','One link monetizes all traffic. Our AI-powered smartlink picks the top offer for each visitor automatically.'],
        ['<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>','rgba(16,185,129,.12)','Fraud Protection','Built-in fraud detection filters bad traffic before it affects your campaigns. Stay clean and compliant.'],
      ];
      foreach ($features as [$icon,$bg,$title,$desc]):
      ?>
      <div class="feat-card">
        <div class="feat-icon" style="background:<?= $bg ?>"><?= $icon ?></div>
        <h3><?= $title ?></h3>
        <p><?= $desc ?></p>
        <div class="feat-arrow">Learn more <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg></div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ── DASHBOARD SHOWCASE ── -->
<div class="showcase" data-reveal>
  <div class="showcase-inner">
    <div class="showcase-wrap">
      <div class="showcase-grid">
        <div class="showcase-text">
          <div class="tag" style="display:inline-flex;align-items:center;gap:6px"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg> Live Dashboard</div>
          <h2>Track Every Dollar in <span class="grad">Real Time</span></h2>
          <p class="section-sub">Our affiliate dashboard gives you full visibility into clicks, conversions, and revenue — updated every second.</p>
          <div class="showcase-list" style="margin-top:24px">
            <?php foreach([
              ['S2S postback integration in minutes','Set up server-to-server tracking with any traffic source in under 5 minutes.'],
              ['Sub-ID level reporting','Break down performance by sub1–sub5, geo, device, OS, and traffic source.'],
              ['Automated fraud filtering','Suspicious clicks are flagged and removed before they affect your account.'],
              ['Instant conversion alerts','Get Telegram or email notifications the moment a conversion fires.'],
            ] as [$title,$desc]): ?>
            <div class="showcase-item">
              <div class="showcase-check"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg></div>
              <div class="showcase-item-text"><strong><?= $title ?></strong> — <?= $desc ?></div>
            </div>
            <?php endforeach; ?>
          </div>
          <div style="margin-top:32px;display:flex;gap:12px">
            <a href="/register" class="btn btn-primary">Start for Free</a>
            <a href="/login" class="btn btn-ghost">Login Now</a>
          </div>
        </div>
        <!-- Mini dashboard - Live auto-updating -->
        <div class="mini-dash">
          <div class="mini-header">
            <span class="mini-title" style="display:inline-flex;align-items:center;gap:6px"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--cyan)" stroke-width="2"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg> Performance Overview</span>
            <span class="mini-date">Last 7 days</span>
          </div>
          <div class="mini-kpis">
            <div class="mini-kpi"><span class="mini-kpi-num" id="sc-revenue" style="color:#10b981">$62K</span><div class="mini-kpi-lbl">Revenue</div></div>
            <div class="mini-kpi"><span class="mini-kpi-num" id="sc-convs" style="color:#a78bfa">35,420</span><div class="mini-kpi-lbl">Convs</div></div>
            <div class="mini-kpi"><span class="mini-kpi-num" id="sc-cr" style="color:#06b6d4">4.3%</span><div class="mini-kpi-lbl">Conv Rate</div></div>
            <div class="mini-kpi"><span class="mini-kpi-num" id="sc-clicks" style="color:#f59e0b">820K</span><div class="mini-kpi-lbl">Clicks</div></div>
          </div>
          <div class="chart-wrap">
            <div class="chart-head"><span>Daily Revenue</span><em id="sc-chart-change">↑ +34% vs last week</em></div>
            <svg id="showcaseChartSvg" viewBox="0 0 280 60" fill="none" style="width:100%;height:60px">
              <defs>
                <linearGradient id="g2" x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0%" stop-color="#10b981" stop-opacity=".3"/>
                  <stop offset="100%" stop-color="#10b981" stop-opacity="0"/>
                </linearGradient>
              </defs>
              <path id="scChartArea" d="M0 52 L40 44 L80 38 L120 28 L160 20 L200 14 L240 8 L280 4 L280 60 L0 60Z" fill="url(#g2)"/>
              <path id="scChartLine" d="M0 52 L40 44 L80 38 L120 28 L160 20 L200 14 L240 8 L280 4" stroke="#10b981" stroke-width="2" stroke-linecap="round"/>
            </svg>
          </div>
          <div class="chart-head" style="margin-bottom:10px"><span class="mini-title" style="font-size:11px">Top Campaigns</span></div>
          <div class="campaign-rows">
            <?php foreach (array_slice($topCampaigns, 0, 3) as $tc): ?>
            <div class="c-row">
              <span class="c-name"><?= htmlspecialchars($tc['name']) ?></span>
              <span class="c-badge badge-<?= $tc['status'] ?>">&#9679;<?= $tc['status'] === 'active' ? 'Active' : 'Pending' ?></span>
              <span class="c-payout"><?= htmlspecialchars($tc['payout']) ?></span>
            </div>
            <?php endforeach; if (empty($topCampaigns)): ?>
            <div class="c-row"><span class="c-name">Dating SOI — US</span><span class="c-badge badge-active">●Active</span><span class="c-payout">$9.00</span></div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ── SERVICES ── -->
<section class="section" id="services" style="background:var(--bg2)" data-reveal>
  <div class="section-inner">
    <div style="display:grid;grid-template-columns:auto 1fr;gap:80px;align-items:center">
      <div class="section-head">
        <div class="tag" style="display:inline-flex;align-items:center;gap:6px"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg> Our Strengths</div>
        <h2>Best <span class="grad">Traffic</span> &amp; Monetization</h2>
        <p class="section-sub">Built around one goal: maximizing your earnings with zero friction and full transparency.</p>
        <div style="margin-top:32px">
          <?php
          $svcs = [
            ['Highest Payouts in Market', 90, 'linear-gradient(90deg,#a78bfa,#7c3aed)'],
            ['All Traffic Verticals', 95, 'linear-gradient(90deg,#06b6d4,#0891b2)'],
            ['Dedicated AM Support', 100, 'linear-gradient(90deg,#10b981,#059669)'],
            ['Global Smartlink', 100, 'linear-gradient(90deg,#f97316,#ea580c)'],
            ['On-Time Payments', 98, 'linear-gradient(90deg,#7c3aed,#6d28d9)'],
          ];
          foreach ($svcs as [$name,$pct,$grad]):
          ?>
          <div class="service-item">
            <div class="service-hdr">
              <span class="service-name"><?= $name ?></span>
              <span class="service-pct"><?= $pct ?>%</span>
            </div>
            <div class="service-bar"><div class="service-fill" style="width:<?= $pct ?>%;background:<?= $grad ?>"></div></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="platform-card">
        <div class="plat-title">Platform Live Stats</div>
        <div class="plat-stat">
          <div class="plat-stat-icon" style="background:rgba(124,58,237,.15);color:#a855f7"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/></svg></div>
          <div><div class="plat-stat-num">300+</div><div class="plat-stat-lbl">Live Offers Available</div></div>
        </div>
        <div class="plat-stat">
          <div class="plat-stat-icon" style="background:rgba(16,185,129,.15);color:#10b981"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg></div>
          <div><div class="plat-stat-num">$<?= number_format($totalPaidAff) ?>+</div><div class="plat-stat-lbl">Total Paid to Affiliates</div></div>
        </div>
        <div class="plat-stat">
          <div class="plat-stat-icon" style="background:rgba(6,182,212,.15);color:#06b6d4"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg></div>
          <div><div class="plat-stat-num">5,000+</div><div class="plat-stat-lbl">Active Affiliates</div></div>
        </div>
        <div class="plat-stat">
          <div class="plat-stat-icon" style="background:rgba(249,115,22,.15);color:#f97316"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg></div>
          <div><div class="plat-stat-num">&lt; 24h</div><div class="plat-stat-lbl">Average Approval Time</div></div>
        </div>
        <div class="plat-stat">
          <div class="plat-stat-icon" style="background:rgba(234,179,8,.15);color:#eab308"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 014 10 15.3 15.3 0 01-4 10 15.3 15.3 0 01-4-10 15.3 15.3 0 014-10z"/></svg></div>
          <div><div class="plat-stat-num">50+</div><div class="plat-stat-lbl">Countries Covered</div></div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ── HOW IT WORKS ── -->
<section class="section" id="how-it-works" data-reveal>
  <div class="section-inner">
    <div class="section-head center">
      <div class="tag" style="display:inline-flex;align-items:center;gap:6px"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg> Get Started</div>
      <h2>Start Earning in <span class="grad">4 Simple Steps</span></h2>
      <p class="section-sub">From registration to your first payout — faster and easier than you think.</p>
    </div>
    <div class="steps-grid" style="margin-top:60px">
      <?php
      $steps = [
        ['1','<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#a855f7" stroke-width="2"><path d="M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>','Create Account','Sign up in 2 minutes. Fill your details, choose your role, and submit for approval.'],
        ['2','<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#06b6d4" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>','Browse Offers','Explore 300+ curated offers across dating, casino, finance, and more verticals.'],
        ['3','<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#f97316" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>','Launch Campaigns','Get your tracking link, set up postbacks, and start driving traffic immediately.'],
        ['4','<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg>','Get Paid','Receive weekly or bi-weekly payouts via your preferred method. Zero delays.'],
      ];
      foreach ($steps as [$num,$icon,$title,$desc]):
      ?>
      <div class="step">
        <div class="step-num"><?= $num ?></div>
        <span class="step-icon" style="display:inline-flex;align-items:center;justify-content:center"><?= $icon ?></span>
        <h3><?= $title ?></h3>
        <p><?= $desc ?></p>
      </div>
      <?php endforeach; ?>
    </div>
    <div style="text-align:center;margin-top:52px">
      <a href="/register" class="btn btn-primary btn-lg">Get Started Free →</a>
    </div>
  </div>
</section>

<!-- ── PAYMENTS ── -->
<section class="section" id="payments" style="background:var(--bg2)" data-reveal>
  <div class="section-inner">
    <div class="section-head center">
      <div class="tag" style="display:inline-flex;align-items:center;gap:6px"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg> Payment Methods</div>
      <h2>Multiple Ways to <span class="grad">Get Paid</span></h2>
      <p class="section-sub">All major payment methods supported with fast processing and low minimums.</p>
    </div>
    <div class="payments-grid" style="margin-top:48px">
      <?php
      $payments = [
        ['<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="1.8"><path d="M3 21h18"/><path d="M3 10h18"/><path d="M5 6l7-3 7 3"/><path d="M4 10v11"/><path d="M20 10v11"/><path d="M8 14v3"/><path d="M12 14v3"/><path d="M16 14v3"/></svg>','Wire Transfer','SWIFT & SEPA','Fast international'],
        ['<svg width="32" height="32" viewBox="0 0 24 24" fill="none"><rect width="24" height="24" rx="6" fill="rgba(0,112,186,0.16)"/><path d="M8.5 17H6.8l1.6-10h4.3c2 0 3.2 1 2.9 2.9-.3 2.1-1.9 3.2-4 3.2h-1.8L8.5 17z" stroke="#38bdf8" stroke-width="1.8" stroke-linejoin="round"/></svg>','PayPal','Worldwide','Instant transfer'],
        ['<svg width="32" height="32" viewBox="0 0 24 24" fill="none"><rect width="24" height="24" rx="6" fill="rgba(255,72,0,0.14)"/><circle cx="12" cy="12" r="5.5" stroke="#fb923c" stroke-width="2.2"/></svg>','Payoneer','Global','150+ currencies'],
        ['<svg width="32" height="32" viewBox="0 0 24 24" fill="none"><rect width="24" height="24" rx="6" fill="rgba(14,165,233,0.15)"/><path d="M6 12l3 4 3-6 3 6 3-4" stroke="#38bdf8" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>','WebMoney','Europe & CIS','Instant'],
        ['<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="1.8"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/><line x1="6" y1="15" x2="11" y2="15"/></svg>','ACH Transfer','US accounts','2–3 days'],
        ['<svg width="32" height="32" viewBox="0 0 24 24" fill="none"><rect width="24" height="24" rx="6" fill="rgba(34,197,94,0.15)"/><circle cx="12" cy="12" r="6" stroke="#22c55e" stroke-width="1.8"/><path d="M9.5 9.5h5M12 9.5v5.5" stroke="#22c55e" stroke-width="1.8" stroke-linecap="round"/></svg>','Crypto','BTC / USDT / ETH','Same day'],
        ['<svg width="32" height="32" viewBox="0 0 24 24" fill="none"><rect width="24" height="24" rx="6" fill="rgba(168,85,247,0.16)"/><path d="M15 8.5c0-1.1-1.3-2-3-2s-3 .9-3 2c0 2.5 6 1.5 6 4.5 0 1.2-1.3 2.2-3 2.2s-3-1-3-2.2" stroke="#c084fc" stroke-width="1.9" stroke-linecap="round"/></svg>','Skrill','Global','Instant'],
        ['<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#a855f7" stroke-width="1.8"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/></svg>','Custom','On request','Any method'],
      ];
      foreach ($payments as [$icon,$name,$note,$speed]):
      ?>
      <div class="payment-card">
        <span class="payment-icon"><?= $icon ?></span>
        <div class="payment-name"><?= $name ?></div>
        <div class="payment-desc"><?= $note ?> · <?= $speed ?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="payments-note">
      <span><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Min. payout $200</span>
      <span><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Weekly &amp; bi-weekly cycles</span>
      <span><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Processed within 24–48h</span>
      <span><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Zero hidden fees</span>
    </div>
  </div>
</section>

<!-- ── TESTIMONIALS ── -->
<section class="section" id="testimonials" data-reveal>
  <div class="section-inner">
    <div class="section-head center">
      <div class="tag">⭐ Reviews</div>
      <h2>What Affiliates <span class="grad">Say About Us</span></h2>
      <p class="section-sub">Don't take our word for it — here's what our top affiliates and advertisers have to say.</p>
    </div>
    <div class="testimonials-grid" style="margin-top:48px">
      <?php
      $testimonials = [
        ['M','#7c3aed','Michael R.','Media Buyer · Dating Vertical',
         '"Best CPA network I\'ve worked with. The payouts are consistently higher than competitors and my AM is always available. Running 5 figures/month here now."',
         '5','$12,400 earned this month'],
        ['S','#06b6d4','Sarah K.','Affiliate Marketer · Push Traffic',
         '"The real-time tracking is incredible. I see conversions as they happen and optimize on the fly. Payouts always on time, every single week without fail."',
         '5','$8,200 earned this month'],
        ['A','#10b981','Alex T.','iGaming Affiliate · Casino',
         '"Great casino offers with the highest CPA rates I\'ve found anywhere. Quick approval, my AM helped me launch within hours. Highly recommend to any serious affiliate."',
         '4','$21,600 earned this month'],
      ];
      foreach ($testimonials as [$initial,$color,$name,$role,$text,$stars,$earnings]):
      ?>
      <div class="testimonial">
        <div class="t-stars"><?= str_repeat('<span class="t-star">★</span>',(int)$stars) ?><?= $stars === '4' ? '<span class="t-star" style="color:#475569">★</span>' : '' ?></div>
        <p class="t-text"><?= $text ?></p>
        <div class="t-author">
          <div class="t-avatar" style="background:<?= $color ?>"><?= $initial ?></div>
          <div>
            <div class="t-name"><?= $name ?></div>
            <div class="t-role"><?= $role ?></div>
            <div class="t-earnings">
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg>
              <?= $earnings ?>
            </div>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ── CTA ── -->
<div class="cta-section" data-reveal>
  <div class="cta-box">
    <div class="tag" style="display:inline-flex;align-items:center;gap:6px"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg> Ready to Start?</div>
    <h2>Join <span class="grad"><?= htmlspecialchars($siteName) ?></span> Today</h2>
    <p>Thousands of affiliates are already earning with us. Takes 2 minutes to sign up and your AM will reach out within 24 hours.</p>
    <div class="cta-btns">
      <a href="/register" class="btn btn-primary btn-lg">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        Join as Affiliate
      </a>
      <a href="/register?role=advertiser" class="btn btn-cyan btn-lg">Run Your Offers →</a>
    </div>
    <div class="cta-perks">
      <?php foreach(['No setup fees','Approved in 24h','Weekly payouts','Dedicated AM','300+ offers'] as $perk): ?>
      <span class="cta-perk">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
        <?= $perk ?>
      </span>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- ── FOOTER ── -->
<footer id="contact">
  <div class="footer-grid">
    <div>
      <?php if ($navLogo): ?>
      <img src="<?= htmlspecialchars($navLogo) ?>" alt="<?= htmlspecialchars($siteName) ?>" style="max-height:44px;width:auto;display:block;margin-bottom:14px" class="landing-logo-img" id="landingFooterLogo">
      <?php else: ?>
      <div class="footer-logo"><?= htmlspecialchars($siteName) ?></div>
      <?php endif; ?>
      <p class="footer-desc"><?= htmlspecialchars($footerDesc) ?></p>
      <div class="social-links">
        <a href="<?= htmlspecialchars($footerSocialTg) ?>" target="_blank" rel="noopener noreferrer" class="social-link" title="Telegram" aria-label="Telegram"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg></a>
        <a href="<?= htmlspecialchars($footerSocialLi) ?>" class="social-link" title="LinkedIn" aria-label="LinkedIn"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 8a6 6 0 016 6v7h-4v-7a2 2 0 00-2-2 2 2 0 00-2 2v7h-4v-7a6 6 0 016-6z"/><rect x="2" y="9" width="4" height="12"/><circle cx="4" cy="4" r="2"/></svg></a>
        <a href="<?= htmlspecialchars($footerSocialTw) ?>" class="social-link" title="X / Twitter" aria-label="Twitter"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4l16 16M20 4L4 20"/></svg></a>
        <a href="<?= htmlspecialchars($footerSocialFb) ?>" class="social-link" title="Facebook" aria-label="Facebook"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 2h-3a5 5 0 00-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 011-1h3z"/></svg></a>
      </div>
    </div>
    <div>
      <h4>Platform</h4>
      <ul class="footer-links">
        <?php foreach ($footerPlatformLinks as $link): ?>
        <li><a href="<?= htmlspecialchars($link['url']) ?>"><?= htmlspecialchars($link['label']) ?></a></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <div>
      <h4>Verticals</h4>
      <ul class="footer-links">
        <?php foreach ($footerVerticalsLinks as $link): ?>
        <li><a href="<?= htmlspecialchars($link['url']) ?>"><?= htmlspecialchars($link['label']) ?></a></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <div>
      <h4>Contact</h4>
      <ul class="footer-links">
        <li><a href="mailto:<?= htmlspecialchars($footerEmail) ?>" style="display:inline-flex;align-items:center;gap:6px"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg> <?= htmlspecialchars($footerEmail) ?></a></li>
        <li><a href="https://t.me/<?= htmlspecialchars(ltrim($footerTelegram, '@')) ?>" target="_blank" rel="noopener noreferrer" style="display:inline-flex;align-items:center;gap:6px"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg> Telegram: <?= htmlspecialchars($footerTelegram) ?></a></li>
        <?php if ($footerLocation): ?><li><a href="#" style="display:inline-flex;align-items:center;gap:6px"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/></svg> <?= htmlspecialchars($footerLocation) ?></a></li><?php endif; ?>
        <?php if ($landingPrivacy): ?><li><a href="/privacy-policy">Privacy Policy</a></li><?php endif; ?>
        <li><a href="/terms-of-service">Terms of Service</a></li>
        <li><a href="/affiliate-agreement">Affiliate Agreement</a></li>
        <li><a href="/anti-fraud-policy">Anti-Fraud Policy</a></li>
        <li><a href="/gdpr-compliance-policy">GDPR Compliance</a></li>
        <li><a href="/refund-payment-policy">Refund Policy</a></li>
        <li><a href="/cookie-policy">Cookie Policy</a></li>
        <li><a href="/dashboard-disclaimers">Dashboard Disclaimers</a></li>
      </ul>
    </div>
  </div>
  <div class="footer-bottom" style="display:flex;flex-direction:column;align-items:center;gap:16px;text-align:center">
    <div style="display:flex;align-items:center;justify-content:center;gap:20px;flex-wrap:wrap">
      <?php if ($footerPoweredBy): ?><p><?= htmlspecialchars($footerPoweredBy) ?></p><?php endif; ?>
      <a href="/terms-of-service" style="font-size:13px;color:var(--muted);transition:.2s" onmouseover="this.style.color='var(--pl)'" onmouseout="this.style.color='var(--muted)'">Terms of Service</a>
      <?php if ($landingPrivacy): ?><a href="/privacy-policy" style="font-size:13px;color:var(--muted);transition:.2s" onmouseover="this.style.color='var(--pl)'" onmouseout="this.style.color='var(--muted)'">Privacy Policy</a><?php endif; ?>
      <a href="/affiliate-agreement" style="font-size:13px;color:var(--muted);transition:.2s" onmouseover="this.style.color='var(--pl)'" onmouseout="this.style.color='var(--muted)'">Affiliate Agreement</a>
      <a href="/anti-fraud-policy" style="font-size:13px;color:var(--muted);transition:.2s" onmouseover="this.style.color='var(--pl)'" onmouseout="this.style.color='var(--muted)'">Anti-Fraud Policy</a>
      <a href="/gdpr-compliance-policy" style="font-size:13px;color:var(--muted);transition:.2s" onmouseover="this.style.color='var(--pl)'" onmouseout="this.style.color='var(--muted)'">GDPR Compliance</a>
      <a href="/refund-payment-policy" style="font-size:13px;color:var(--muted);transition:.2s" onmouseover="this.style.color='var(--pl)'" onmouseout="this.style.color='var(--muted)'">Refund Policy</a>
      <a href="/cookie-policy" style="font-size:13px;color:var(--muted);transition:.2s" onmouseover="this.style.color='var(--pl)'" onmouseout="this.style.color='var(--muted)'">Cookie Policy</a>
      <a href="/dashboard-disclaimers" style="font-size:13px;color:var(--muted);transition:.2s" onmouseover="this.style.color='var(--pl)'" onmouseout="this.style.color='var(--muted)'">Dashboard Disclaimers</a>
    </div>
    <p>&copy; <?= date('Y') ?> <?= htmlspecialchars($siteName) ?>. <?= htmlspecialchars($footerCopyright) ?></p>
  </div>
</footer>

<script>
// Hamburger menu
(function(){
  const ham = document.getElementById('hamBtn');
  const nl  = document.getElementById('navLinks');
  if (!ham || !nl) return;
  ham.addEventListener('click', function(e) {
    e.stopPropagation();
    nl.classList.toggle('open');
    ham.setAttribute('aria-expanded', nl.classList.contains('open') ? 'true' : 'false');
  });
  // Close drawer when a link is tapped or when tapping outside
  nl.addEventListener('click', function(e) {
    if (e.target.tagName === 'A') nl.classList.remove('open');
  });
  document.addEventListener('click', function(e) {
    if (nl.classList.contains('open') && !nl.contains(e.target) && e.target !== ham && !ham.contains(e.target)) {
      nl.classList.remove('open');
    }
  });
})();

// Nav scroll shadow
window.addEventListener('scroll', () => {
  document.getElementById('mainNav').classList.toggle('scrolled', window.scrollY > 20);
});

// Smooth scroll
document.querySelectorAll('a[href^="#"]').forEach(a => {
  a.addEventListener('click', e => {
    const el = document.getElementById(a.getAttribute('href').slice(1));
    if (el) { e.preventDefault(); el.scrollIntoView({ behavior:'smooth', block:'start' }); }
  });
});

// Reveal on scroll
if ('IntersectionObserver' in window) {
  const ro = new IntersectionObserver(entries => {
    entries.forEach(e => { if (e.isIntersecting) { e.target.classList.add('visible'); ro.unobserve(e.target); } });
  }, { threshold: 0.1 });
  document.querySelectorAll('[data-reveal]').forEach(el => ro.observe(el));
} else {
  document.querySelectorAll('[data-reveal]').forEach(el => el.classList.add('visible'));
}

// Animated counters
function animCount(el, end, suffix = '', prefix = '') {
  const dur = 2200, start = performance.now();
  const run = now => {
    const p = Math.min((now - start) / dur, 1);
    const ease = 1 - Math.pow(1 - p, 3);
    el.textContent = prefix + Math.round(ease * end).toLocaleString() + suffix;
    if (p < 1) requestAnimationFrame(run);
  };
  requestAnimationFrame(run);
}
const co = new IntersectionObserver(entries => {
  entries.forEach(e => {
    if (!e.isIntersecting) return;
    e.target.querySelectorAll('[data-count]').forEach(el => {
      const suffix = el.textContent.includes('%') ? '%' : el.textContent.includes('K') ? 'K+' : '+';
      const prefix = el.textContent.includes('$') ? '$' : '';
      animCount(el, parseInt(el.dataset.count), suffix, prefix);
    });
    // Hero stats
    document.querySelectorAll('.h-stat-num[data-count]').forEach(el => {
      const prefix = el.textContent.includes('$') ? '$' : '';
      animCount(el, parseInt(el.dataset.count), '+', prefix);
    });
    co.unobserve(e.target);
  });
}, { threshold: 0.3 });
document.querySelectorAll('.stats-band, .hero-stats-row').forEach(el => co.observe(el));

// Service bar animation
const sbo = new IntersectionObserver(entries => {
  entries.forEach(e => {
    if (!e.isIntersecting) return;
    e.target.querySelectorAll('.service-fill').forEach(bar => {
      const w = bar.style.width; bar.style.width = '0';
      setTimeout(() => bar.style.width = w, 100);
    });
    sbo.unobserve(e.target);
  });
}, { threshold: 0.3 });
document.querySelectorAll('#services').forEach(el => sbo.observe(el));

// ── Landing page theme sync ──
// Reads pref_theme cookie and applies theme immediately on load and on cookie changes
(function() {
  function getCookie(name) {
    const m = document.cookie.match('(?:^|;)\\s*' + name + '=([^;]*)');
    return m ? decodeURIComponent(m[1]) : null;
  }
  function applyLandingTheme(theme) {
    document.documentElement.setAttribute('data-theme', theme);
    document.body.className = document.body.className.replace(/\btheme-\S+/g, '').trim();
    document.body.classList.add('theme-' + theme);
  }
  // Apply theme from cookie (handles case where PHP cookie wasn't available on first load)
  const cookieTheme = getCookie('pref_theme');
  if (cookieTheme === 'light' || cookieTheme === 'dark') {
    applyLandingTheme(cookieTheme);
  }
  // Listen for theme changes from other tabs/panels via localStorage
  window.addEventListener('storage', function(e) {
    if (e.key === 'pref-theme' && (e.newValue === 'light' || e.newValue === 'dark')) {
      applyLandingTheme(e.newValue);
    }
  });
})();

// ── DAILY STATS — seeded once per day, never live-flickering ──
(function() {
  // ── Daily seed: integer = YYYYMMDD (changes exactly at midnight) ──
  function todaySeed() {
    var d = new Date();
    return d.getFullYear() * 10000 + (d.getMonth()+1) * 100 + d.getDate();
  }

  // Simple deterministic pseudo-random from a seed (mulberry32)
  function makeRng(seed) {
    var s = seed >>> 0;
    return function() {
      s += 0x6D2B79F5;
      var t = Math.imul(s ^ (s >>> 15), 1 | s);
      t ^= t + Math.imul(t ^ (t >>> 7), 61 | t);
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }

  function rndRange(rng, min, max) { return rng() * (max - min) + min; }
  function rndInt(rng, min, max)   { return Math.floor(rndRange(rng, min, max)); }
  function fmt(n)     { return Math.round(n).toLocaleString('en-US'); }
  function fmtMoney(n) {
    if (n >= 1000000) return '$' + (n/1000000).toFixed(1) + 'M';
    if (n >= 1000)    return '$' + (n/1000).toFixed(0) + 'K';
    return '$' + n.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2});
  }
  function fmtClicks(n) {
    if (n >= 1000000) return (n/1000000).toFixed(1) + 'M';
    if (n >= 1000)    return (n/1000).toFixed(0) + 'K';
    return fmt(n);
  }
  function setEl(id, v) { var e=document.getElementById(id); if(e) e.textContent=v; }

  // ── Build today's numbers once ──
  var seed = todaySeed();
  var rng  = makeRng(seed);

  // Hero dashboard
  var heroRev    = rndRange(rng, 22000, 48000);
  var heroConvs  = rndInt(rng, 6000, 19000);
  var heroClicks = rndInt(rng, 35000, 95000);
  var heroRevPctRaw = rndRange(rng, 4, 28);
  var heroRevUp  = rng() > 0.3; // 70% chance up
  var heroConvHr = rndInt(rng, 12, 80);
  var heroWeekMult = rndRange(rng, 2.4, 3.6);
  // Hero chart y-values (0=top, 80=bottom) — descending to look like growth
  var heroChartPts = [68, 60, 52, 42, 32, 20, 10];
  for (var i = 0; i < heroChartPts.length; i++) {
    heroChartPts[i] = Math.max(4, Math.min(70, heroChartPts[i] + rndRange(rng, -8, 8)));
  }
  // Ensure chart trends upward (right side lower y = higher on screen)
  heroChartPts[6] = Math.min(heroChartPts[5] - 2, heroChartPts[6]);
  heroChartPts[6] = Math.max(4, heroChartPts[6]);

  // Showcase
  var scRev    = rndRange(rng, 45000, 95000);
  var scConvs  = rndInt(rng, 25000, 68000);
  var scClicks = rndInt(rng, 100000, 1800000);
  var scRevUp  = rng() > 0.2;
  var scChgPct = rndRange(rng, 5, 22);
  var scChartPts = [54, 46, 38, 28, 20, 12, 7, 3];
  for (var j = 0; j < scChartPts.length; j++) {
    scChartPts[j] = Math.max(2, Math.min(56, scChartPts[j] + rndRange(rng, -6, 6)));
  }
  scChartPts[7] = Math.min(scChartPts[6] - 1, scChartPts[7]);
  scChartPts[7] = Math.max(2, scChartPts[7]);

  // Payout float card
  var weeklyPayout = (heroRev * heroWeekMult * 0.42).toFixed(2);
  var crHero = (heroConvs / heroClicks * 100).toFixed(2);
  var crSc   = (scConvs  / scClicks   * 100).toFixed(1);

  // ── Render chart SVG paths ──
  function renderHeroChart() {
    var xs = [0, 50, 100, 150, 200, 250, 300, 340];
    var ys = heroChartPts.slice(0, 7).concat([heroChartPts[6] - 2]);
    var linePts = xs.map(function(x,i){ return x + ' ' + ys[i]; }).join(' L');
    var la = document.getElementById('heroChartArea');
    var ll = document.getElementById('heroChartLine');
    if (la) la.setAttribute('d', 'M' + linePts + ' L340 80 L0 80 Z');
    if (ll) ll.setAttribute('d', 'M' + linePts);
    ['hcp1','hcp2','hcp3','hcp4','hcp5','hcp6','hcp7'].forEach(function(id, i) {
      var el = document.getElementById(id); if (el) el.setAttribute('cy', ys[i]);
    });
  }

  function renderShowcaseChart() {
    var xs = [0, 40, 80, 120, 160, 200, 240, 280];
    var linePts = xs.map(function(x,i){ return x + ' ' + scChartPts[i]; }).join(' L');
    var la = document.getElementById('scChartArea');
    var ll = document.getElementById('scChartLine');
    if (la) la.setAttribute('d', 'M' + linePts + ' L280 60 L0 60Z');
    if (ll) ll.setAttribute('d', 'M' + linePts);
  }

  // ── Write all stats to DOM — called once on load ──
  function applyStats() {
    // Hero KPIs
    var revStr = '$' + heroRev.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2});
    setEl('hero-revenue',     revStr);
    setEl('hero-rev-change',  (heroRevUp ? '↑ +' : '↓ ') + heroRevPctRaw.toFixed(1) + '% vs yesterday');
    setEl('hero-convs',       fmt(heroConvs));
    setEl('hero-convs-change','↑ +' + heroConvHr + ' this hour');
    setEl('hero-clicks',      fmt(heroClicks));
    setEl('hero-clicks-change','↑ CR: ' + crHero + '%');
    setEl('hero-chart-total', '$' + Math.round(heroRev * heroWeekMult).toLocaleString('en-US'));
    renderHeroChart();

    // Floating cards
    var fcPayout = document.querySelector('.float-card .fc-value.green');
    if (fcPayout) fcPayout.textContent = '$' + weeklyPayout;
    var fcCr = document.querySelector('.float-card-2 .fc-value');
    if (fcCr) fcCr.textContent = crHero + '%';

    // Showcase KPIs
    setEl('sc-revenue',      fmtMoney(scRev));
    setEl('sc-convs',        fmt(scConvs));
    setEl('sc-cr',           crSc + '%');
    setEl('sc-clicks',       fmtClicks(scClicks));
    setEl('sc-chart-change', (scRevUp ? '↓ ' : '↑ +') + scChgPct.toFixed(0) + '% vs last week');
    renderShowcaseChart();
  }

  // ── Schedule refresh at next midnight ──
  function scheduleNextDay() {
    var now  = new Date();
    var next = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1, 0, 0, 5);
    var msUntilMidnight = next - now;
    setTimeout(function() {
      // Reload page at midnight so PHP & JS both pick up the new date seed
      window.location.reload();
    }, msUntilMidnight);
  }

  window.addEventListener('DOMContentLoaded', function() {
    applyStats();
    scheduleNextDay();
  });
})();
</script>
<?php if (class_exists('SeoManager')) SeoManager::renderFooter('/'); ?>
</body>
</html>
