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
    $landingTheme  = 'light';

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
    $paidSum = 0;
    try {
        $paidSum = db()->query("SELECT SUM(amount) FROM payment_requests WHERE status='paid'")->fetchColumn() ?: 0;
    } catch (Throwable $e) {
        $paidSum = 0;
    }
    $totalPaidAff = floor(35000 + (float)$paidSum);
} else {
    $siteName = 'eliteali.com'; $siteUrl = ''; $logoPath = ''; $loginLogoPath = '';
    $totalPaidAff = 35000;
    $faviconPath = ''; $landingTerms = ''; $landingPrivacy = '';
    $landingTheme = 'light';
    $footerDesc = 'Global performance & affiliate network. Connecting top advertisers with the world\'s best affiliates since 2023.';
    $footerCopyright = 'EdgeSoft Ltd. All Rights Reserved. | eliteali.com CPA Affiliate Network';
    $footerPoweredBy = '';
    $footerSocialTg = 'https://t.me/contotis'; $footerSocialLi = '#'; $footerSocialTw = '#'; $footerSocialFb = '#';
    $siteSlug = 'eliteali.com';
    $footerEmail = 'support@eliteali.com'; $footerTelegram = '@contotis'; $footerLocation = 'London, England';
    $footerPlatformLinks  = parseFooterLinks("Sign Up|/register\nLogin|/login\nFeatures|#features\nHow It Works|#how-it-works\nPayments|#payments");
    $footerVerticalsLinks = parseFooterLinks("Dating CPA|#\nCasino iGaming|#\nFinance Offers|#\nSOI / DOI Flows|#\nNutra & Health|#");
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
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<?php if (class_exists('SeoManager')) SeoManager::renderHead($siteName . ' – Global Performance & Affiliate Network', $footerDesc ?? '', '/'); else { ?>
<title><?= htmlspecialchars($siteName) ?> – Global Performance & Affiliate Network</title>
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
  --primary:#4f46e5;
  --primary-dark:#3730a3;
  --primary-light:#6366f1;
  --primary-soft:#eef2ff;
  --cyan:#0ea5e9;
  --cyan-soft:#e0f2fe;
  --emerald:#10b981;
  --emerald-soft:#d1fae5;
  --amber:#f59e0b;
  --amber-soft:#fef3c7;
  --coral:#f97316;
  --bg:#f8fafc;
  --bg-alt:#f1f5f9;
  --surface:#ffffff;
  --surface-glass:rgba(255,255,255,0.82);
  --border:rgba(15,23,42,0.08);
  --border-strong:rgba(79,70,229,0.22);
  --text:#0f172a;
  --text-secondary:#334155;
  --muted:#64748b;
  --shadow-sm:0 4px 12px rgba(15,23,42,0.05),0 1px 2px rgba(15,23,42,0.04);
  --shadow-3d:0 22px 45px -12px rgba(15,23,42,0.12),0 8px 18px -6px rgba(79,70,229,0.08),inset 0 1px 0 rgba(255,255,255,0.95);
  --shadow-3d-hover:0 32px 64px -14px rgba(79,70,229,0.22),0 14px 26px -8px rgba(15,23,42,0.10),inset 0 1px 0 rgba(255,255,255,1);
  --radius:20px;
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
h1,h2,h3,h4,.nav-logo,.footer-logo{font-family:'Plus Jakarta Sans','Inter',sans-serif}
a{text-decoration:none;color:inherit}
button{font-family:inherit}

/* ── 3D AMBIENT LIGHT BACKGROUND ── */
.bg-scene{
  position:fixed;inset:0;pointer-events:none;z-index:0;overflow:hidden;
  background:
    radial-gradient(ellipse 65% 50% at 10% 0%, rgba(99,102,241,0.12) 0%, transparent 65%),
    radial-gradient(ellipse 55% 45% at 92% 12%, rgba(14,165,233,0.11) 0%, transparent 65%),
    radial-gradient(ellipse 50% 45% at 50% 100%, rgba(16,185,129,0.07) 0%, transparent 70%),
    var(--bg);
}
.bg-grid{
  position:absolute;inset:0;
  background-image:
    linear-gradient(rgba(15,23,42,0.03) 1px, transparent 1px),
    linear-gradient(90deg, rgba(15,23,42,0.03) 1px, transparent 1px);
  background-size:48px 48px;
  mask-image:radial-gradient(ellipse 80% 60% at 50% 25%, #000 35%, transparent 100%);
}
.sphere-3d{
  position:absolute;border-radius:50%;
  box-shadow:inset -14px -18px 34px rgba(15,23,42,0.08), inset 12px 12px 24px rgba(255,255,255,0.9), 0 24px 48px rgba(79,70,229,0.12);
}
.sphere-1{
  width:150px;height:150px;top:110px;right:7%;
  background:radial-gradient(circle at 32% 28%, #ffffff 0%, #e0e7ff 45%, #a5b4fc 100%);
  opacity:.75;
}
.sphere-2{
  width:92px;height:92px;top:520px;left:4%;
  background:radial-gradient(circle at 30% 30%, #ffffff 0%, #bae6fd 50%, #38bdf8 100%);
  opacity:.65;
}
.sphere-3{
  width:68px;height:68px;top:240px;left:46%;
  background:radial-gradient(circle at 30% 25%, #ffffff 0%, #a7f3d0 55%, #34d399 100%);
  opacity:.55;
}
@media (prefers-reduced-motion: no-preference){
  .sphere-1{animation:floatSlow 8s ease-in-out infinite}
  .sphere-2{animation:floatSlow 10s ease-in-out -3s infinite}
  .sphere-3{animation:floatSlow 7s ease-in-out -1.5s infinite}
}
@keyframes floatSlow{
  0%,100%{transform:translate3d(0,0,0)}
  50%{transform:translate3d(0,-16px,0)}
}

/* ── NAVIGATION ── */
.site-nav{
  position:fixed;top:14px;left:50%;transform:translateX(-50%);
  width:min(1260px, calc(100% - 32px));
  z-index:1000;height:68px;padding:0 22px;
  display:flex;align-items:center;gap:24px;
  background:rgba(255,255,255,0.82);
  backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);
  border:1px solid rgba(255,255,255,0.9);
  border-radius:18px;
  box-shadow:0 12px 32px -10px rgba(15,23,42,0.10), 0 1px 2px rgba(15,23,42,0.05);
  transition:box-shadow .25s ease, background-color .25s ease;
}
.site-nav.scrolled{
  background:rgba(255,255,255,0.95);
  box-shadow:0 18px 40px -12px rgba(15,23,42,0.16), 0 2px 6px rgba(79,70,229,0.06);
}
.nav-logo{
  font-size:21px;font-weight:800;letter-spacing:-0.6px;
  display:inline-flex;align-items:center;gap:10px;flex-shrink:0;
  color:var(--text);
}
.logo-cube{
  width:34px;height:34px;border-radius:10px;
  background:linear-gradient(135deg,var(--primary),var(--cyan));
  display:inline-flex;align-items:center;justify-content:center;color:#fff;font-size:15px;font-weight:800;
  box-shadow:0 8px 18px -4px rgba(79,70,229,0.45), inset 0 1px 1px rgba(255,255,255,0.5);
}
.nav-links{display:flex;align-items:center;gap:6px;list-style:none;margin:0 auto}
.nav-links a{
  color:var(--text-secondary);font-size:14px;font-weight:500;
  padding:8px 14px;border-radius:10px;
  transition:color .2s, background-color .2s;
}
.nav-links a:hover{color:var(--primary);background:var(--primary-soft)}
.nav-actions{display:flex;align-items:center;gap:10px;flex-shrink:0}

/* ── 3D TACTILE BUTTONS ── */
.btn{
  display:inline-flex;align-items:center;justify-content:center;gap:8px;
  padding:10px 20px;border-radius:12px;font-size:14px;font-weight:600;
  border:none;cursor:pointer;white-space:nowrap;
  transition:transform .2s cubic-bezier(.22,1,.36,1), box-shadow .2s ease, background-color .2s ease, border-color .2s ease, color .2s ease;
}
.btn-primary{
  background:linear-gradient(180deg, #6366f1 0%, #4f46e5 100%);
  color:#fff;
  box-shadow:
    0 10px 22px -6px rgba(79,70,229,0.50),
    0 3px 0 #3730a3,
    inset 0 1px 0 rgba(255,255,255,0.35);
}
.btn-primary:hover{
  transform:translateY(-2px);
  box-shadow:
    0 16px 30px -6px rgba(79,70,229,0.55),
    0 5px 0 #3730a3,
    inset 0 1px 0 rgba(255,255,255,0.45);
}
.btn-primary:active{
  transform:translateY(2px);
  box-shadow:0 4px 12px -4px rgba(79,70,229,0.45), 0 1px 0 #3730a3;
}
.btn-surface{
  background:#ffffff;color:var(--text);
  border:1px solid rgba(15,23,42,0.12);
  box-shadow:0 6px 14px -6px rgba(15,23,42,0.12), 0 2px 0 rgba(15,23,42,0.06);
}
.btn-surface:hover{
  transform:translateY(-2px);border-color:rgba(79,70,229,0.35);color:var(--primary);
  box-shadow:0 12px 24px -8px rgba(79,70,229,0.18), 0 4px 0 rgba(79,70,229,0.12);
}
.btn-ghost{background:transparent;color:var(--text-secondary);padding:10px 16px}
.btn-ghost:hover{color:var(--primary);background:var(--primary-soft)}
.btn-lg{padding:14px 28px;font-size:15px;border-radius:14px}

.ham{
  display:none;flex-direction:column;gap:5px;
  background:var(--surface);border:1px solid var(--border);
  border-radius:10px;padding:9px;cursor:pointer;margin-left:auto;
}
.ham span{width:20px;height:2px;background:var(--text);border-radius:2px;transition:transform .25s, opacity .25s}

/* ── HERO SECTION WITH 3D STAGE ── */
main{position:relative;z-index:1}
.hero{
  max-width:1280px;margin:0 auto;
  padding:136px 24px 88px;
  display:grid;grid-template-columns:1.02fr 0.98fr;gap:56px;align-items:center;
}
.hero-badge{
  display:inline-flex;align-items:center;gap:9px;
  background:#ffffff;border:1px solid rgba(79,70,229,0.18);
  border-radius:999px;padding:6px 16px 6px 10px;
  font-size:13px;font-weight:600;color:var(--primary);
  box-shadow:0 8px 20px -8px rgba(79,70,229,0.22);
  margin-bottom:24px;
}
.badge-dot{
  width:9px;height:9px;border-radius:50%;background:var(--emerald);
  box-shadow:0 0 0 4px rgba(16,185,129,0.2);
}
.hero h1{
  font-size:clamp(38px,4.6vw,60px);
  font-weight:800;line-height:1.08;letter-spacing:-0.03em;
  color:var(--text);margin-bottom:20px;
}
.grad-text{
  background:linear-gradient(135deg, #4f46e5 0%, #0ea5e9 60%, #10b981 100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
}
.hero-sub{
  font-size:17px;color:var(--muted);line-height:1.75;
  max-width:520px;margin-bottom:32px;
}
.hero-btns{display:flex;gap:14px;flex-wrap:wrap;margin-bottom:38px}
.hero-trust{display:flex;align-items:center;gap:14px;margin-bottom:36px}
.trust-avatars{display:flex}
.trust-avatar{
  width:36px;height:36px;border-radius:50%;border:2.5px solid #fff;margin-left:-10px;
  display:flex;align-items:center;justify-content:center;font-weight:700;font-size:13px;color:#fff;
  box-shadow:0 6px 14px rgba(15,23,42,0.12);
}
.trust-avatar:first-child{margin-left:0}
.trust-text{font-size:13.5px;color:var(--muted)}
.trust-text strong{color:var(--text)}

.hero-metrics{
  display:grid;grid-template-columns:repeat(3,1fr);gap:14px;max-width:500px;
}
.hero-metric{
  background:rgba(255,255,255,0.88);
  border:1px solid rgba(255,255,255,0.95);
  border-radius:16px;padding:14px 16px;
  box-shadow:0 12px 26px -10px rgba(15,23,42,0.09), inset 0 1px 0 #fff;
}
.hero-metric-num{
  display:block;font-family:'Plus Jakarta Sans',sans-serif;
  font-size:22px;font-weight:800;color:var(--text);line-height:1.15;
}
.hero-metric-lbl{font-size:11.5px;color:var(--muted);font-weight:600;margin-top:3px}

/* ── 3D HERO STAGE ── */
.hero-stage{
  perspective:1400px;
  position:relative;
  padding:28px 18px 34px;
}
.stage-card-3d{
  --rx:6deg;--ry:-8deg;--gx:50%;--gy:20%;
  position:relative;
  transform-style:preserve-3d;
  transform:rotateX(var(--rx)) rotateY(var(--ry));
  transition:transform .28s cubic-bezier(.22,1,.36,1);
  background:linear-gradient(155deg, #ffffff 0%, #f8faff 100%);
  border:1px solid rgba(255,255,255,0.95);
  border-radius:26px;
  padding:24px;
  box-shadow:
    -18px 28px 56px -14px rgba(15,23,42,0.16),
    12px 16px 36px -12px rgba(79,70,229,0.16),
    0 1px 0 rgba(255,255,255,1) inset,
    0 -3px 0 rgba(79,70,229,0.08) inset;
}
.stage-card-3d::after{
  content:'';position:absolute;inset:0;border-radius:26px;pointer-events:none;
  background:radial-gradient(circle 320px at var(--gx) var(--gy), rgba(255,255,255,0.75), transparent 60%);
  opacity:.7;
}
.stage-base-shadow{
  position:absolute;left:10%;right:10%;bottom:4px;height:32px;
  background:radial-gradient(ellipse at center, rgba(79,70,229,0.22) 0%, transparent 72%);
  filter:blur(12px);z-index:-1;
}
.dm-topbar{
  display:flex;align-items:center;justify-content:space-between;
  padding-bottom:14px;margin-bottom:16px;border-bottom:1px solid var(--border);
}
.dm-dots{display:flex;align-items:center;gap:7px}
.dm-dot{width:10px;height:10px;border-radius:50%}
.dm-title{font-size:12.5px;font-weight:600;color:var(--muted);margin-left:8px}
.dm-live-pill{
  display:inline-flex;align-items:center;gap:6px;
  background:var(--emerald-soft);color:#047857;
  font-size:11px;font-weight:700;padding:4px 10px;border-radius:999px;
}
.dm-kpis{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:16px;transform:translateZ(18px)}
.dm-kpi{
  background:#ffffff;border:1px solid var(--border);border-radius:14px;padding:12px;
  box-shadow:0 8px 18px -8px rgba(15,23,42,0.08);
}
.dm-kpi-lbl{font-size:10.5px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.dm-kpi-val{font-family:'Plus Jakarta Sans',sans-serif;font-size:18px;font-weight:800;margin-top:4px;color:var(--text)}
.dm-kpi-val.emerald{color:#059669}
.dm-kpi-val.indigo{color:var(--primary)}
.dm-kpi-val.cyan{color:#0284c7}
.dm-kpi-delta{font-size:10.5px;color:#059669;font-weight:600;margin-top:2px}

.dm-chart-box{
  background:#f8fafc;border:1px solid var(--border);border-radius:16px;
  padding:14px 16px;margin-bottom:14px;transform:translateZ(12px);
}
.dm-chart-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;font-size:12px;font-weight:600;color:var(--text-secondary)}
.dm-chart-head strong{color:#059669}
.dm-rows{display:flex;flex-direction:column;gap:8px;transform:translateZ(10px)}
.dm-row{
  display:grid;grid-template-columns:1fr auto auto;align-items:center;gap:10px;
  background:#ffffff;border:1px solid var(--border);border-radius:12px;padding:9px 12px;font-size:12px;
}
.dm-row-name{font-weight:600;color:var(--text-secondary)}
.dm-row-pay{font-weight:800;color:var(--text)}
.pill{padding:3px 9px;border-radius:999px;font-size:10.5px;font-weight:700}
.pill-active{background:var(--emerald-soft);color:#047857}
.pill-pending{background:var(--amber-soft);color:#b45309}

/* Floating 3D Satellite Widgets */
.float-3d{
  position:absolute;
  background:rgba(255,255,255,0.95);
  backdrop-filter:blur(14px);
  border:1px solid rgba(255,255,255,1);
  border-radius:18px;padding:12px 16px;
  box-shadow:0 22px 44px -10px rgba(15,23,42,0.18), 0 4px 12px rgba(79,70,229,0.10);
  transform:translateZ(52px);
  display:flex;align-items:center;gap:12px;
}
.float-top-right{top:-18px;right:-14px}
.float-bottom-left{bottom:-18px;left:-18px}
.float-icon{
  width:40px;height:40px;border-radius:12px;display:flex;align-items:center;justify-content:center;
  font-size:18px;flex-shrink:0;
}
.float-icon.emerald{background:linear-gradient(135deg,#10b981,#34d399);color:#fff;box-shadow:0 8px 16px -4px rgba(16,185,129,0.45)}
.float-icon.indigo{background:linear-gradient(135deg,#4f46e5,#0ea5e9);color:#fff;box-shadow:0 8px 16px -4px rgba(79,70,229,0.45)}
.float-lbl{font-size:10.5px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.float-val{font-family:'Plus Jakarta Sans',sans-serif;font-size:16px;font-weight:800;color:var(--text)}
.float-sub{font-size:11px;color:#059669;font-weight:600}

/* ── TICKER WITH PAUSE CONTROL (WCAG 2.2.2) ── */
.ticker-wrap{
  position:relative;overflow:hidden;
  background:#ffffff;border-top:1px solid var(--border);border-bottom:1px solid var(--border);
  padding:16px 0;
}
.ticker-controls{
  position:absolute;right:16px;top:50%;transform:translateY(-50%);z-index:5;
  background:linear-gradient(90deg, transparent, #ffffff 28%);padding-left:28px;
}
.ticker-btn{
  background:#f1f5f9;border:1px solid var(--border);color:var(--text-secondary);
  border-radius:999px;padding:6px 12px;font-size:12px;font-weight:600;cursor:pointer;
  transition:background-color .2s, color .2s;
}
.ticker-btn:hover{background:var(--primary-soft);color:var(--primary)}
.ticker-track{display:flex;gap:36px;width:max-content}
@media (prefers-reduced-motion: no-preference){
  .ticker-track{animation:marquee 30s linear infinite}
  .ticker-wrap.paused .ticker-track,
  .ticker-track:hover{animation-play-state:paused}
}
@keyframes marquee{from{transform:translate3d(0,0,0)}to{transform:translate3d(-50%,0,0)}}
.ticker-chip{
  display:inline-flex;align-items:center;gap:10px;
  background:var(--bg);border:1px solid var(--border);
  border-radius:999px;padding:8px 18px;font-size:13.5px;font-weight:600;color:var(--text-secondary);
  box-shadow:0 4px 10px -4px rgba(15,23,42,0.06);white-space:nowrap;
}

/* ── SECTIONS & SCROLL REVEAL ── */
.section{padding:92px 24px}
.section-alt{background:linear-gradient(180deg, #f1f5f9 0%, #f8fafc 100%);border-top:1px solid var(--border);border-bottom:1px solid var(--border)}
.container{max-width:1240px;margin:0 auto}
.sec-head{max-width:640px;margin-bottom:54px}
.sec-head.center{text-align:center;margin-left:auto;margin-right:auto}
.sec-pill{
  display:inline-flex;align-items:center;gap:7px;
  background:var(--primary-soft);color:var(--primary);
  border:1px solid rgba(79,70,229,0.16);
  border-radius:999px;padding:5px 14px;font-size:12px;font-weight:700;
  text-transform:uppercase;letter-spacing:.06em;margin-bottom:14px;
}
.sec-head h2{
  font-size:clamp(28px,3.6vw,44px);font-weight:800;line-height:1.12;
  letter-spacing:-0.025em;color:var(--text);margin-bottom:14px;
}
.sec-head p{font-size:16.5px;color:var(--muted);line-height:1.7}

/* Compositor-safe scroll reveal with progressive enhancement */
@media (prefers-reduced-motion: no-preference){
  @supports ((animation-timeline: view()) and (animation-range: entry)){
    @keyframes reveal-up{
      from{opacity:0;transform:translate3d(0,28px,0) scale(0.98)}
      to{opacity:1;transform:translate3d(0,0,0) scale(1)}
    }
    .reveal-item{
      animation:reveal-up auto ease-out both;
      animation-timeline:view();
      animation-range:entry 0% entry 32%;
    }
  }
}
.reveal-fallback{opacity:0;transform:translate3d(0,24px,0);transition:opacity .55s ease, transform .55s cubic-bezier(.22,1,.36,1)}
.reveal-fallback.is-visible{opacity:1;transform:translate3d(0,0,0)}

/* ── 3D STATS BAND ── */
.stats-grid{
  display:grid;grid-template-columns:repeat(5,1fr);gap:18px;
}
.stat-card-3d{
  background:#ffffff;border:1px solid rgba(255,255,255,0.95);
  border-radius:22px;padding:28px 20px;text-align:center;
  box-shadow:var(--shadow-3d);
  transition:transform .25s cubic-bezier(.22,1,.36,1), box-shadow .25s ease;
}
.stat-card-3d:hover{transform:translateY(-6px);box-shadow:var(--shadow-3d-hover)}
.stat-num{
  display:block;font-family:'Plus Jakarta Sans',sans-serif;
  font-size:34px;font-weight:800;line-height:1.1;margin-bottom:6px;
  background:linear-gradient(135deg, var(--primary) 0%, var(--cyan) 100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
}
.stat-lbl{font-size:13px;font-weight:600;color:var(--muted)}

/* ── 3D FEATURE CARDS ── */
.features-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:22px;perspective:1200px}
.card-3d{
  --rx:0deg;--ry:0deg;
  background:#ffffff;
  border:1px solid rgba(15,23,42,0.07);
  border-radius:22px;padding:30px 26px;
  box-shadow:var(--shadow-3d);
  transform-style:preserve-3d;
  transform:rotateX(var(--rx)) rotateY(var(--ry));
  transition:transform .22s cubic-bezier(.22,1,.36,1), box-shadow .25s ease, border-color .25s ease;
  position:relative;
}
.card-3d:hover{
  border-color:rgba(79,70,229,0.28);
  box-shadow:var(--shadow-3d-hover);
}
.icon-3d{
  width:56px;height:56px;border-radius:16px;
  display:flex;align-items:center;justify-content:center;font-size:24px;
  margin-bottom:20px;transform:translateZ(24px);
  box-shadow:0 12px 22px -8px rgba(15,23,42,0.18), inset 0 1px 1px rgba(255,255,255,0.65);
}
.icon-indigo{background:linear-gradient(135deg,#6366f1,#4f46e5);color:#fff}
.icon-cyan{background:linear-gradient(135deg,#38bdf8,#0284c7);color:#fff}
.icon-emerald{background:linear-gradient(135deg,#34d399,#059669);color:#fff}
.icon-amber{background:linear-gradient(135deg,#fbbf24,#d97706);color:#fff}
.icon-coral{background:linear-gradient(135deg,#fb923c,#ea580c);color:#fff}
.icon-rose{background:linear-gradient(135deg,#f472b6,#db2777);color:#fff}
.card-3d h3{font-size:18px;font-weight:700;color:var(--text);margin-bottom:10px;transform:translateZ(16px)}
.card-3d p{font-size:14.5px;color:var(--muted);line-height:1.68;transform:translateZ(10px)}

/* ── 3D SHOWCASE PANEL ── */
.showcase-card{
  background:linear-gradient(135deg, #ffffff 0%, #eef2ff 55%, #e0f2fe 100%);
  border:1px solid rgba(255,255,255,0.95);
  border-radius:30px;padding:48px;
  box-shadow:0 30px 65px -18px rgba(79,70,229,0.18), 0 8px 20px -8px rgba(15,23,42,0.08);
  display:grid;grid-template-columns:1fr 1.05fr;gap:44px;align-items:center;
}
.check-list{display:flex;flex-direction:column;gap:14px;margin-top:26px}
.check-item{display:flex;align-items:flex-start;gap:12px;font-size:14.5px;color:var(--text-secondary)}
.check-badge{
  width:24px;height:24px;border-radius:50%;flex-shrink:0;margin-top:1px;
  background:linear-gradient(135deg,#10b981,#059669);color:#fff;
  display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:800;
  box-shadow:0 6px 14px -4px rgba(16,185,129,0.5);
}
.showcase-dash-wrap{perspective:1200px}
.showcase-dash{
  background:#ffffff;border:1px solid rgba(15,23,42,0.08);border-radius:22px;padding:24px;
  box-shadow:0 26px 54px -14px rgba(15,23,42,0.16), 0 4px 12px rgba(79,70,229,0.08);
  transform:rotateY(-5deg) rotateX(3deg);
  transition:transform .35s cubic-bezier(.22,1,.36,1);
}
.showcase-dash:hover{transform:rotateY(0deg) rotateX(0deg)}
.mini-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin:16px 0}
.mini-kpi{
  background:var(--bg);border:1px solid var(--border);border-radius:12px;
  padding:12px 8px;text-align:center;
}
.mini-kpi strong{display:block;font-family:'Plus Jakarta Sans',sans-serif;font-size:17px;font-weight:800}
.mini-kpi span{font-size:11px;color:var(--muted);font-weight:600}

/* ── 3D STEPS (HOW IT WORKS) ── */
.steps-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:22px;position:relative}
.step-card-3d{
  background:#ffffff;border:1px solid var(--border);border-radius:22px;
  padding:30px 24px;text-align:center;
  box-shadow:var(--shadow-3d);
  transition:transform .25s cubic-bezier(.22,1,.36,1), box-shadow .25s ease;
}
.step-card-3d:hover{transform:translateY(-8px);box-shadow:var(--shadow-3d-hover)}
.step-orb{
  width:64px;height:64px;border-radius:20px;margin:0 auto 20px;
  background:linear-gradient(135deg, var(--primary) 0%, var(--cyan) 100%);
  color:#fff;font-family:'Plus Jakarta Sans',sans-serif;font-size:22px;font-weight:800;
  display:flex;align-items:center;justify-content:center;
  box-shadow:0 14px 28px -8px rgba(79,70,229,0.5), inset 0 2px 2px rgba(255,255,255,0.45);
}
.step-card-3d h3{font-size:17px;font-weight:700;margin-bottom:8px;color:var(--text)}
.step-card-3d p{font-size:14px;color:var(--muted);line-height:1.65}

/* ── PAYMENTS GRID ── */
.payments-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:20px}
.pay-card-3d{
  background:#ffffff;border:1px solid var(--border);border-radius:20px;padding:24px;
  display:flex;align-items:center;gap:16px;
  box-shadow:var(--shadow-3d);
  transition:transform .25s cubic-bezier(.22,1,.36,1), box-shadow .25s ease, border-color .25s ease;
}
.pay-card-3d:hover{transform:translateY(-5px);border-color:rgba(79,70,229,0.28);box-shadow:var(--shadow-3d-hover)}
.pay-icon{
  width:52px;height:52px;border-radius:14px;
  background:var(--primary-soft);color:var(--primary);
  display:flex;align-items:center;justify-content:center;font-size:24px;flex-shrink:0;
}
.pay-title{font-size:16px;font-weight:700;color:var(--text)}
.pay-sub{font-size:13px;color:var(--muted);margin-top:2px}

/* ── TESTIMONIALS ── */
.testi-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:22px}
.testi-card{
  background:#ffffff;border:1px solid var(--border);border-radius:22px;padding:28px;
  box-shadow:var(--shadow-3d);display:flex;flex-direction:column;justify-content:space-between;gap:20px;
}
.stars{color:#f59e0b;font-size:15px;letter-spacing:2px;margin-bottom:10px}
.testi-quote{font-size:14.5px;color:var(--text-secondary);line-height:1.7}
.testi-author{display:flex;align-items:center;gap:12px}
.testi-av{
  width:42px;height:42px;border-radius:50%;color:#fff;font-weight:700;
  display:flex;align-items:center;justify-content:center;flex-shrink:0;
}
.testi-name{font-size:14.5px;font-weight:700;color:var(--text)}
.testi-role{font-size:12.5px;color:var(--muted)}

/* ── 3D CTA BANNER ── */
.cta-section{padding:40px 24px 96px}
.cta-card-3d{
  max-width:1240px;margin:0 auto;
  background:linear-gradient(135deg, #4f46e5 0%, #2563eb 52%, #0ea5e9 100%);
  border-radius:30px;padding:64px 48px;text-align:center;color:#fff;
  position:relative;overflow:hidden;
  box-shadow:0 32px 68px -16px rgba(79,70,229,0.45), inset 0 1px 0 rgba(255,255,255,0.35);
}
.cta-card-3d::before{
  content:'';position:absolute;top:-120px;right:-80px;width:360px;height:360px;border-radius:50%;
  background:radial-gradient(circle, rgba(255,255,255,0.22) 0%, transparent 70%);
}
.cta-card-3d h2{font-size:clamp(28px,3.8vw,44px);font-weight:800;letter-spacing:-0.025em;margin-bottom:14px;position:relative}
.cta-card-3d p{font-size:17px;color:rgba(255,255,255,0.9);max-width:580px;margin:0 auto 30px;position:relative}
.cta-btns{display:flex;justify-content:center;gap:14px;flex-wrap:wrap;position:relative}
.btn-white{
  background:#ffffff;color:var(--primary-dark);
  box-shadow:0 12px 26px -6px rgba(15,23,42,0.28), 0 3px 0 rgba(15,23,42,0.12);
}
.btn-white:hover{transform:translateY(-2px);box-shadow:0 18px 34px -6px rgba(15,23,42,0.34), 0 5px 0 rgba(15,23,42,0.14)}
.btn-outline-white{
  background:rgba(255,255,255,0.14);color:#fff;border:1px solid rgba(255,255,255,0.38);
}
.btn-outline-white:hover{background:rgba(255,255,255,0.22);transform:translateY(-2px)}
.cta-perks{
  display:flex;justify-content:center;gap:12px;flex-wrap:wrap;margin-top:26px;position:relative;
}
.cta-perk{
  background:rgba(255,255,255,0.14);border:1px solid rgba(255,255,255,0.24);
  border-radius:999px;padding:5px 14px;font-size:12.5px;font-weight:600;
}

/* ── FOOTER ── */
footer{
  background:#ffffff;border-top:1px solid var(--border);
  padding:72px 24px 36px;position:relative;z-index:1;
}
.footer-grid{
  max-width:1240px;margin:0 auto 48px;
  display:grid;grid-template-columns:1.5fr 1fr 1fr 1.2fr;gap:40px;
}
.footer-logo{font-size:22px;font-weight:800;color:var(--text);margin-bottom:12px}
.footer-desc{font-size:14px;color:var(--muted);line-height:1.7;max-width:320px;margin-bottom:20px}
.social-links{display:flex;gap:10px}
.social-link{
  width:38px;height:38px;border-radius:11px;background:var(--bg);border:1px solid var(--border);
  display:inline-flex;align-items:center;justify-content:center;color:var(--text-secondary);
  transition:transform .2s, background-color .2s, color .2s, border-color .2s;
}
.social-link:hover{background:var(--primary);color:#fff;border-color:var(--primary);transform:translateY(-2px)}
footer h4{font-size:14px;font-weight:700;color:var(--text);text-transform:uppercase;letter-spacing:.05em;margin-bottom:16px}
.footer-links{list-style:none;display:flex;flex-direction:column;gap:10px}
.footer-links a{font-size:14px;color:var(--muted);transition:color .2s}
.footer-links a:hover{color:var(--primary)}
.footer-bottom{
  max-width:1240px;margin:0 auto;padding-top:28px;border-top:1px solid var(--border);
  display:flex;flex-direction:column;align-items:center;gap:14px;text-align:center;
}
.footer-legal{display:flex;align-items:center;justify-content:center;gap:18px;flex-wrap:wrap}
.footer-legal a{font-size:13px;color:var(--muted);transition:color .2s}
.footer-legal a:hover{color:var(--primary)}
.footer-copy{font-size:13px;color:var(--muted)}

/* ── RESPONSIVE ── */
@media (max-width:1080px){
  .hero{grid-template-columns:1fr;padding-top:120px;gap:44px}
  .hero-stage{max-width:620px;margin:0 auto;width:100%}
  .stats-grid{grid-template-columns:repeat(3,1fr)}
  .features-grid,.payments-grid,.testi-grid{grid-template-columns:repeat(2,1fr)}
  .showcase-card{grid-template-columns:1fr;padding:34px}
  .steps-grid{grid-template-columns:repeat(2,1fr)}
  .footer-grid{grid-template-columns:repeat(2,1fr)}
}
@media (max-width:768px){
  .nav-links,.nav-actions{display:none}
  .ham{display:flex}
  .site-nav.open .nav-links{
    display:flex;flex-direction:column;align-items:stretch;
    position:absolute;top:76px;left:0;right:0;
    background:#ffffff;border:1px solid var(--border);border-radius:18px;
    padding:14px;box-shadow:0 24px 48px rgba(15,23,42,0.16);
  }
  .site-nav.open .nav-actions{
    display:flex;position:absolute;top:310px;left:0;right:0;
    background:#ffffff;border:1px solid var(--border);border-radius:16px;
    padding:12px;justify-content:center;box-shadow:0 20px 40px rgba(15,23,42,0.14);
  }
  .stage-card-3d,.showcase-dash{transform:none!important}
  .float-3d{position:static;transform:none;margin-top:12px}
  .dm-kpis{grid-template-columns:1fr}
  .mini-kpis{grid-template-columns:repeat(2,1fr)}
  .stats-grid,.features-grid,.payments-grid,.testi-grid,.steps-grid,.footer-grid{grid-template-columns:1fr}
  .hero-metrics{grid-template-columns:repeat(3,1fr);gap:8px}
  .cta-card-3d{padding:44px 24px}
}
</style>
</head>
<body>

<!-- 3D Ambient Light Scene -->
<div class="bg-scene" aria-hidden="true">
  <div class="bg-grid"></div>
  <div class="sphere-3d sphere-1"></div>
  <div class="sphere-3d sphere-2"></div>
  <div class="sphere-3d sphere-3"></div>
</div>

<!-- Navigation -->
<nav class="site-nav" id="mainNav" aria-label="Main navigation">
  <a href="/" class="nav-logo">
    <?php if ($navLogo): ?>
      <img src="<?= htmlspecialchars($navLogo) ?>" alt="<?= htmlspecialchars($siteName) ?>" style="max-height:36px;width:auto;display:block">
    <?php else: ?>
      <span class="logo-cube" aria-hidden="true"><?= htmlspecialchars(strtoupper(substr($siteName, 0, 1))) ?></span>
      <span><?= htmlspecialchars($siteName) ?></span>
    <?php endif; ?>
  </a>

  <ul class="nav-links" id="navLinks">
    <li><a href="#features">Features</a></li>
    <li><a href="#analytics">Analytics</a></li>
    <li><a href="#how-it-works">How It Works</a></li>
    <li><a href="#payments">Payments</a></li>
    <li><a href="#testimonials">Reviews</a></li>
  </ul>

  <div class="nav-actions">
    <a href="/login" class="btn btn-ghost">Sign In</a>
    <a href="/register" class="btn btn-primary">Get Started</a>
  </div>

  <button type="button" class="ham" id="hamBtn" aria-label="Toggle menu" aria-expanded="false">
    <span></span><span></span><span></span>
  </button>
</nav>

<main>
  <!-- 3D HERO SECTION -->
  <section class="hero" id="hero-wrap">
    <div class="hero-left">
      <div class="hero-badge">
        <span class="badge-dot" aria-hidden="true"></span>
        <span>Trusted by 5,000+ Affiliates &amp; Media Buyers Worldwide</span>
      </div>

      <h1>
        Scale Your <span class="grad-text">Affiliate Revenue</span> With Next-Gen 3D Speed
      </h1>

      <p class="hero-sub">
        <?= htmlspecialchars($siteName) ?> connects elite affiliates and advertisers with exclusive high-converting CPA offers, real-time AI Smartlinks, cookieless tracking, and fast weekly payouts.
      </p>

      <div class="hero-btns">
        <a href="/register" class="btn btn-primary btn-lg">Start Earning Free &rarr;</a>
        <a href="/register?role=advertiser" class="btn btn-surface btn-lg">Become an Advertiser</a>
      </div>

      <div class="hero-trust">
        <div class="trust-avatars" aria-hidden="true">
          <?php foreach([['#4f46e5','M'],['#0ea5e9','S'],['#10b981','A'],['#f97316','R'],['#ec4899','K']] as [$c,$l]): ?>
          <span class="trust-avatar" style="background:<?= $c ?>"><?= $l ?></span>
          <?php endforeach; ?>
        </div>
        <div class="trust-text">
          <strong>$<?= number_format($totalPaidAff) ?>+</strong> paid to partners on time with <strong>4.9/5</strong> rating
        </div>
      </div>

      <div class="hero-metrics">
        <div class="hero-metric">
          <span class="hero-metric-num">300+</span>
          <span class="hero-metric-lbl">Direct Offers</span>
        </div>
        <div class="hero-metric">
          <span class="hero-metric-num">190+</span>
          <span class="hero-metric-lbl">Global GEOs</span>
        </div>
        <div class="hero-metric">
          <span class="hero-metric-num">99.98%</span>
          <span class="hero-metric-lbl">Track Uptime</span>
        </div>
      </div>
    </div>

    <!-- Interactive 3D Hero Dashboard Stage -->
    <div class="hero-stage" id="heroStage">
      <div class="stage-card-3d" id="heroCard3d">
        <div class="dm-topbar">
          <div class="dm-dots">
            <span class="dm-dot" style="background:#ef4444"></span>
            <span class="dm-dot" style="background:#f59e0b"></span>
            <span class="dm-dot" style="background:#10b981"></span>
            <span class="dm-title"><?= htmlspecialchars($siteName) ?> Live Console</span>
          </div>
          <span class="dm-live-pill">&#9679; Live Telemetry</span>
        </div>

        <div class="dm-kpis">
          <div class="dm-kpi">
            <div class="dm-kpi-lbl">Today Revenue</div>
            <div class="dm-kpi-val emerald" id="hero-revenue">$18,247.50</div>
            <div class="dm-kpi-delta">&#8593; +23.4%</div>
          </div>
          <div class="dm-kpi">
            <div class="dm-kpi-lbl">Conversions</div>
            <div class="dm-kpi-val indigo" id="hero-convs">5,142</div>
            <div class="dm-kpi-delta">&#8593; +18 / hr</div>
          </div>
          <div class="dm-kpi">
            <div class="dm-kpi-lbl">Clicks</div>
            <div class="dm-kpi-val cyan" id="hero-clicks">30,291</div>
            <div class="dm-kpi-delta">CR 4.31%</div>
          </div>
        </div>

        <div class="dm-chart-box">
          <div class="dm-chart-head">
            <span>7-Day Performance Curve</span>
            <strong id="hero-chart-total">$48,218</strong>
          </div>
          <svg viewBox="0 0 340 84" fill="none" xmlns="http://www.w3.org/2000/svg" style="width:100%;height:84px;display:block" aria-hidden="true">
            <defs>
              <linearGradient id="lightAreaGrad" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" stop-color="#4f46e5" stop-opacity="0.28"/>
                <stop offset="100%" stop-color="#0ea5e9" stop-opacity="0.01"/>
              </linearGradient>
              <linearGradient id="lightLineGrad" x1="0" y1="0" x2="1" y2="0">
                <stop offset="0%" stop-color="#4f46e5"/>
                <stop offset="55%" stop-color="#0ea5e9"/>
                <stop offset="100%" stop-color="#10b981"/>
              </linearGradient>
            </defs>
            <path d="M0 68 L50 56 L100 48 L150 38 L200 28 L250 18 L300 12 L340 8 L340 84 L0 84 Z" fill="url(#lightAreaGrad)"/>
            <path d="M0 68 L50 56 L100 48 L150 38 L200 28 L250 18 L300 12 L340 8" stroke="url(#lightLineGrad)" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
            <circle cx="150" cy="38" r="4" fill="#4f46e5" stroke="#fff" stroke-width="2"/>
            <circle cx="250" cy="18" r="4" fill="#0ea5e9" stroke="#fff" stroke-width="2"/>
            <circle cx="340" cy="8" r="5" fill="#10b981" stroke="#fff" stroke-width="2"/>
          </svg>
        </div>

        <div class="dm-rows">
          <?php foreach (array_slice($topCampaigns, 0, 3) as $tc): ?>
          <div class="dm-row">
            <span class="dm-row-name"><?= htmlspecialchars($tc['name']) ?></span>
            <span class="pill <?= $tc['status'] === 'active' ? 'pill-active' : 'pill-pending' ?>"><?= ucfirst($tc['status']) ?></span>
            <span class="dm-row-pay"><?= htmlspecialchars($tc['payout']) ?></span>
          </div>
          <?php endforeach; ?>
        </div>

        <!-- Floating 3D Satellite Cards -->
        <div class="float-3d float-top-right">
          <div class="float-icon emerald" aria-hidden="true">&#10003;</div>
          <div>
            <div class="float-lbl">Instant Payout</div>
            <div class="float-val">+$1,420.00</div>
            <div class="float-sub">USDT TRC-20 Sent</div>
          </div>
        </div>

        <div class="float-3d float-bottom-left">
          <div class="float-icon indigo" aria-hidden="true">&#9889;</div>
          <div>
            <div class="float-lbl">AI Smartlink</div>
            <div class="float-val">+34.8% EPC</div>
            <div class="float-sub">Auto-Optimized</div>
          </div>
        </div>
      </div>
      <div class="stage-base-shadow" aria-hidden="true"></div>
    </div>
  </section>

  <!-- VERTICALS TICKER WITH PAUSE BUTTON -->
  <div class="ticker-wrap" id="tickerWrap" role="region" aria-label="Supported verticals">
    <div class="ticker-controls">
      <button type="button" class="ticker-btn" id="tickerToggle">Pause</button>
    </div>
    <div class="ticker-track">
      <?php
      $verticals = [
        ['&#128149;','Dating SOI / DOI'],
        ['&#127920;','iGaming & Casino'],
        ['&#128179;','Finance & Crypto'],
        ['&#128138;','Nutra & Health'],
        ['&#128241;','Mobile Apps & CPI'],
        ['&#127873;','Sweepstakes'],
        ['&#128722;','E-Commerce CPA'],
        ['&#127918;','Gaming & Esports'],
      ];
      for ($dup = 0; $dup < 2; $dup++):
        foreach ($verticals as [$ic, $lbl]): ?>
        <div class="ticker-chip"><span aria-hidden="true"><?= $ic ?></span><?= $lbl ?></div>
      <?php endforeach; endfor; ?>
    </div>
  </div>

  <!-- 3D STATS BAND -->
  <section class="section">
    <div class="container">
      <div class="stats-grid reveal-item">
        <div class="stat-card-3d">
          <span class="stat-num">$<?= number_format($totalPaidAff) ?>+</span>
          <span class="stat-lbl">Total Paid Out</span>
        </div>
        <div class="stat-card-3d">
          <span class="stat-num">5,000+</span>
          <span class="stat-lbl">Active Affiliates</span>
        </div>
        <div class="stat-card-3d">
          <span class="stat-num">300+</span>
          <span class="stat-lbl">Exclusive Offers</span>
        </div>
        <div class="stat-card-3d">
          <span class="stat-num">190+</span>
          <span class="stat-lbl">Countries Covered</span>
        </div>
        <div class="stat-card-3d">
          <span class="stat-num">&lt;15ms</span>
          <span class="stat-lbl">Redirect Speed</span>
        </div>
      </div>
    </div>
  </section>

  <!-- 3D FEATURES GRID -->
  <section class="section section-alt" id="features">
    <div class="container">
      <div class="sec-head center reveal-item">
        <span class="sec-pill">Why <?= htmlspecialchars($siteName) ?></span>
        <h2>Built for High-Volume <span class="grad-text">Performance Marketing</span></h2>
        <p>Every tool media buyers and advertisers need — engineered with clean UX, real-time accuracy, and zero friction.</p>
      </div>

      <div class="features-grid">
        <?php
        $features = [
          ['icon-indigo', '&#9889;', 'Real-Time S2S Tracking', 'Sub-millisecond click attribution, cookieless direct linking, and instant postback delivery with automatic retry queues.'],
          ['icon-cyan', '&#129302;', 'AI Smartlink Optimization', 'Automatically routes every visitor by GEO, device, OS, and live EPC to maximize revenue from 100% of your traffic.'],
          ['icon-emerald', '&#128176;', 'Fast Weekly Payouts', 'Reliable weekly and bi-weekly withdrawals via USDT, Wire, PayPal, Wise, and Payoneer with low minimums.'],
          ['icon-amber', '&#128737;', 'In-House Fraud Shield', 'Real-time VPN, proxy, bot, and CTIT anomaly detection protects advertisers and keeps offer payouts high.'],
          ['icon-coral', '&#128202;', 'Pivot & SubID Analytics', 'Slice clicks, conversions, CR, and EPC across 5 SubIDs, GEOs, browsers, and landing pages in real time.'],
          ['icon-rose', '&#129309;', 'Dedicated Account Managers', 'Direct Telegram and Skype access to experienced affiliate managers who help unlock private bumps and exclusive caps.'],
        ];
        foreach ($features as [$cls, $ico, $title, $desc]): ?>
        <article class="card-3d tilt-card reveal-item">
          <div class="icon-3d <?= $cls ?>" aria-hidden="true"><?= $ico ?></div>
          <h3><?= $title ?></h3>
          <p><?= $desc ?></p>
        </article>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- 3D ANALYTICS SHOWCASE -->
  <section class="section" id="analytics">
    <div class="container">
      <div class="showcase-card reveal-item">
        <div>
          <span class="sec-pill">Live Control Center</span>
          <h2 style="font-size:clamp(26px,3.2vw,40px);font-weight:800;line-height:1.15;margin-bottom:14px">
            Crystal-Clear Insights in <span class="grad-text">Real Time</span>
          </h2>
          <p style="color:var(--muted);font-size:15.5px;line-height:1.7">
            Monitor clicks, EPC, conversion rates, and live payout balances from a clean light dashboard designed for fast decisions.
          </p>
          <div class="check-list">
            <div class="check-item"><span class="check-badge">&#10003;</span><span><strong>Instant S2S Postbacks</strong> — Compatible with Voluum, RedTrack, Binom, Keitaro &amp; Bemob.</span></div>
            <div class="check-item"><span class="check-badge">&#10003;</span><span><strong>Direct-Linking JS SDK</strong> — Track landing pages without redirect loss.</span></div>
            <div class="check-item"><span class="check-badge">&#10003;</span><span><strong>Live Telegram Alerts</strong> — Get notified on conversions, cap alerts, and payouts.</span></div>
          </div>
          <div style="margin-top:28px">
            <a href="/register" class="btn btn-primary btn-lg">Explore Live Dashboard &rarr;</a>
          </div>
        </div>

        <div class="showcase-dash-wrap">
          <div class="showcase-dash">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
              <strong style="font-size:15px">Partner Performance</strong>
              <span class="pill pill-active">Last 30 Days</span>
            </div>
            <div class="mini-kpis">
              <div class="mini-kpi"><strong style="color:#059669">$62K</strong><span>Revenue</span></div>
              <div class="mini-kpi"><strong style="color:var(--primary)">35,420</strong><span>Leads</span></div>
              <div class="mini-kpi"><strong style="color:#0284c7">4.3%</strong><span>Conv. Rate</span></div>
              <div class="mini-kpi"><strong style="color:#d97706">820K</strong><span>Clicks</span></div>
            </div>
            <div class="dm-chart-box" style="margin-bottom:12px">
              <div class="dm-chart-head"><span>Daily Earnings</span><strong>&#8593; +34% vs last month</strong></div>
              <svg viewBox="0 0 280 62" fill="none" style="width:100%;height:62px;display:block" aria-hidden="true">
                <defs>
                  <linearGradient id="scGrad" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" stop-color="#10b981" stop-opacity="0.28"/>
                    <stop offset="100%" stop-color="#10b981" stop-opacity="0"/>
                  </linearGradient>
                </defs>
                <path d="M0 52 L40 44 L80 39 L120 28 L160 22 L200 14 L240 9 L280 4 L280 62 L0 62 Z" fill="url(#scGrad)"/>
                <path d="M0 52 L40 44 L80 39 L120 28 L160 22 L200 14 L240 9 L280 4" stroke="#10b981" stroke-width="2.5" stroke-linecap="round"/>
              </svg>
            </div>
            <div class="dm-rows">
              <?php foreach (array_slice($topCampaigns, 0, 3) as $tc): ?>
              <div class="dm-row">
                <span class="dm-row-name"><?= htmlspecialchars($tc['name']) ?></span>
                <span class="pill <?= $tc['status'] === 'active' ? 'pill-active' : 'pill-pending' ?>"><?= ucfirst($tc['status']) ?></span>
                <span class="dm-row-pay"><?= htmlspecialchars($tc['payout']) ?></span>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- HOW IT WORKS -->
  <section class="section section-alt" id="how-it-works">
    <div class="container">
      <div class="sec-head center reveal-item">
        <span class="sec-pill">Quick Start</span>
        <h2>Launch Your First Campaign in <span class="grad-text">4 Simple Steps</span></h2>
        <p>From registration to your first payout — fast approval and zero technical headaches.</p>
      </div>

      <div class="steps-grid">
        <?php
        $steps = [
          ['01', 'Create Account', 'Sign up in 60 seconds and get fast approval from our onboarding team.'],
          ['02', 'Pick Top Offers', 'Choose from 300+ direct CPA, CPL, SOI, and Smartlink campaigns across 190+ GEOs.'],
          ['03', 'Drive Traffic', 'Launch via tracking links or our cookieless JS SDK with live S2S postbacks.'],
          ['04', 'Get Paid Fast', 'Withdraw earnings weekly via USDT, Wire, PayPal, Wise, or Payoneer.'],
        ];
        foreach ($steps as [$num, $title, $desc]): ?>
        <div class="step-card-3d reveal-item">
          <div class="step-orb"><?= $num ?></div>
          <h3><?= $title ?></h3>
          <p><?= $desc ?></p>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- PAYMENTS -->
  <section class="section" id="payments">
    <div class="container">
      <div class="sec-head center reveal-item">
        <span class="sec-pill">Global Payouts</span>
        <h2>Flexible, On-Time <span class="grad-text">Payment Methods</span></h2>
        <p>Get paid the way you prefer with transparent reporting and automated invoicing.</p>
      </div>

      <div class="payments-grid">
        <?php
        $payments = [
          ['&#8383;', 'USDT / Crypto', 'TRC-20 & ERC-20 instant settlements'],
          ['&#127974;', 'Bank Wire', 'SWIFT & SEPA global transfers'],
          ['&#128179;', 'PayPal', 'Fast digital wallet withdrawals'],
          ['&#127760;', 'Wise', 'Multi-currency low-fee payouts'],
          ['&#128181;', 'Payoneer', 'Direct affiliate card & bank payout'],
          ['&#128274;', 'Paxum', 'Popular performance marketing wallet'],
        ];
        foreach ($payments as [$ico, $title, $sub]): ?>
        <div class="pay-card-3d reveal-item">
          <div class="pay-icon" aria-hidden="true"><?= $ico ?></div>
          <div>
            <div class="pay-title"><?= $title ?></div>
            <div class="pay-sub"><?= $sub ?></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- TESTIMONIALS -->
  <section class="section section-alt" id="testimonials">
    <div class="container">
      <div class="sec-head center reveal-item">
        <span class="sec-pill">Partner Reviews</span>
        <h2>Loved by <span class="grad-text">Top Media Buyers</span></h2>
        <p>See why thousands of affiliates and advertisers trust <?= htmlspecialchars($siteName) ?> every day.</p>
      </div>

      <div class="testi-grid">
        <?php
        $reviews = [
          ['"Switching our Tier-1 Dating and Finance traffic here boosted our EPC by 28% in the first two weeks. Payouts always land on schedule."', 'Marcus V.', 'Media Buyer · Berlin', '#4f46e5', 'MV'],
          ['"The cookieless tracking and real-time S2S postbacks are rock solid. Our account manager helped us unlock private bumps within days."', 'Sarah K.', 'Affiliate Team Lead · London', '#0ea5e9', 'SK'],
          ['"As an advertiser, the built-in fraud detection saved us thousands in junk clicks while scaling clean conversions across Europe."', 'Daniel R.', 'Performance Director · Amsterdam', '#10b981', 'DR'],
        ];
        foreach ($reviews as [$quote, $name, $role, $color, $init]): ?>
        <blockquote class="testi-card reveal-item">
          <div>
            <div class="stars" aria-label="5 out of 5 stars">&#9733;&#9733;&#9733;&#9733;&#9733;</div>
            <p class="testi-quote"><?= $quote ?></p>
          </div>
          <div class="testi-author">
            <span class="testi-av" style="background:<?= $color ?>"><?= $init ?></span>
            <div>
              <div class="testi-name"><?= $name ?></div>
              <div class="testi-role"><?= $role ?></div>
            </div>
          </div>
        </blockquote>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- 3D CTA BANNER -->
  <section class="cta-section">
    <div class="cta-card-3d reveal-item">
      <h2>Ready to Multiply Your Performance Revenue?</h2>
      <p>Join <?= htmlspecialchars($siteName) ?> today and get instant access to exclusive offers, AI Smartlinks, and weekly payouts.</p>
      <div class="cta-btns">
        <a href="/register" class="btn btn-white btn-lg">Create Affiliate Account</a>
        <a href="/register?role=advertiser" class="btn btn-outline-white btn-lg">Launch Advertiser Campaign</a>
      </div>
      <div class="cta-perks">
        <?php foreach(['No setup fees','Fast 24h approval','Weekly payouts','Dedicated AM','300+ direct offers'] as $perk): ?>
        <span class="cta-perk">&#10003; <?= $perk ?></span>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
</main>

<!-- FOOTER -->
<footer id="contact">
  <div class="footer-grid">
    <div>
      <?php if ($navLogo): ?>
        <img src="<?= htmlspecialchars($navLogo) ?>" alt="<?= htmlspecialchars($siteName) ?>" style="max-height:42px;width:auto;display:block;margin-bottom:14px">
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
        <li><a href="mailto:<?= htmlspecialchars($footerEmail) ?>"><?= htmlspecialchars($footerEmail) ?></a></li>
        <li><a href="https://t.me/<?= htmlspecialchars(ltrim($footerTelegram, '@')) ?>" target="_blank" rel="noopener noreferrer">Telegram: <?= htmlspecialchars($footerTelegram) ?></a></li>
        <?php if ($footerLocation): ?><li><span><?= htmlspecialchars($footerLocation) ?></span></li><?php endif; ?>
        <?php if ($landingPrivacy): ?><li><a href="/privacy-policy">Privacy Policy</a></li><?php endif; ?>
        <li><a href="/terms-of-service">Terms of Service</a></li>
        <li><a href="/affiliate-agreement">Affiliate Agreement</a></li>
        <li><a href="/anti-fraud-policy">Anti-Fraud Policy</a></li>
      </ul>
    </div>
  </div>

  <div class="footer-bottom">
    <div class="footer-legal">
      <?php if ($footerPoweredBy): ?><span><?= htmlspecialchars($footerPoweredBy) ?></span><?php endif; ?>
      <a href="/terms-of-service">Terms of Service</a>
      <?php if ($landingPrivacy): ?><a href="/privacy-policy">Privacy Policy</a><?php endif; ?>
      <a href="/affiliate-agreement">Affiliate Agreement</a>
      <a href="/anti-fraud-policy">Anti-Fraud Policy</a>
      <a href="/gdpr-compliance-policy">GDPR Compliance</a>
      <a href="/refund-payment-policy">Refund Policy</a>
      <a href="/cookie-policy">Cookie Policy</a>
      <a href="/dashboard-disclaimers">Dashboard Disclaimers</a>
    </div>
    <p class="footer-copy">&copy; <?= date('Y') ?> <?= htmlspecialchars($siteName) ?>. <?= htmlspecialchars($footerCopyright) ?></p>
  </div>
</footer>

<script>
(function () {
  var nav = document.getElementById('mainNav');
  var ham = document.getElementById('hamBtn');

  window.addEventListener('scroll', function () {
    if (window.scrollY > 20) nav.classList.add('scrolled');
    else nav.classList.remove('scrolled');
  }, { passive: true });

  if (ham) {
    ham.addEventListener('click', function () {
      var open = nav.classList.toggle('open');
      ham.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.querySelectorAll('#navLinks a').forEach(function (a) {
      a.addEventListener('click', function () {
        nav.classList.remove('open');
        ham.setAttribute('aria-expanded', 'false');
      });
    });
  }

  // Accessible ticker pause/play control
  var tickerWrap = document.getElementById('tickerWrap');
  var tickerToggle = document.getElementById('tickerToggle');
  if (tickerWrap && tickerToggle) {
    tickerToggle.addEventListener('click', function () {
      var paused = tickerWrap.classList.toggle('paused');
      tickerToggle.textContent = paused ? 'Play' : 'Pause';
    });
  }

  var allowMotion = window.matchMedia('(prefers-reduced-motion: no-preference)').matches;
  var finePointer = window.matchMedia('(pointer: fine)').matches;

  // Interactive 3D Hero Stage Tilt
  var heroStage = document.getElementById('heroStage');
  var heroCard = document.getElementById('heroCard3d');
  if (allowMotion && finePointer && heroStage && heroCard) {
    heroStage.addEventListener('mousemove', function (e) {
      var r = heroStage.getBoundingClientRect();
      var x = (e.clientX - r.left) / r.width;
      var y = (e.clientY - r.top) / r.height;
      var ry = ((x - 0.5) * 16).toFixed(2);
      var rx = ((0.5 - y) * 14).toFixed(2);
      heroCard.style.setProperty('--rx', rx + 'deg');
      heroCard.style.setProperty('--ry', ry + 'deg');
      heroCard.style.setProperty('--gx', Math.round(x * 100) + '%');
      heroCard.style.setProperty('--gy', Math.round(y * 100) + '%');
    });
    heroStage.addEventListener('mouseleave', function () {
      heroCard.style.setProperty('--rx', '6deg');
      heroCard.style.setProperty('--ry', '-8deg');
      heroCard.style.setProperty('--gx', '50%');
      heroCard.style.setProperty('--gy', '20%');
    });
  }

  // Interactive 3D Tilt for Feature Cards
  if (allowMotion && finePointer) {
    document.querySelectorAll('.tilt-card').forEach(function (card) {
      card.addEventListener('mousemove', function (e) {
        var r = card.getBoundingClientRect();
        var x = (e.clientX - r.left) / r.width;
        var y = (e.clientY - r.top) / r.height;
        card.style.setProperty('--rx', ((0.5 - y) * 10).toFixed(2) + 'deg');
        card.style.setProperty('--ry', ((x - 0.5) * 10).toFixed(2) + 'deg');
      });
      card.addEventListener('mouseleave', function () {
        card.style.setProperty('--rx', '0deg');
        card.style.setProperty('--ry', '0deg');
      });
    });
  }

  // Scroll-reveal fallback when native CSS scroll-driven animations are not supported
  if (allowMotion && !(window.CSS && CSS.supports('(animation-timeline: view()) and (animation-range: entry)'))) {
    var items = document.querySelectorAll('.reveal-item');
    if ('IntersectionObserver' in window) {
      var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (entry.isIntersecting) {
            entry.target.classList.add('is-visible');
            io.unobserve(entry.target);
          }
        });
      }, { threshold: 0.12 });
      items.forEach(function (el) {
        el.classList.add('reveal-fallback');
        io.observe(el);
      });
    }
  }
})();
</script>
<?php if (class_exists('SeoManager')) SeoManager::renderFooter('/'); ?>
</body>
</html>
