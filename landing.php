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
    $landingTheme  = 'light';

    // Footer settings
    $footerDesc        = setting('footer_desc', 'Global performance & affiliate network. Connecting top advertisers with the world\'s best affiliates since 2023.');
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
    $footerPlatformLinks  = parseFooterLinks(setting('footer_platform_links', "Sign Up|/register\nLogin|/login\nPlatform|#platform\nSolutions|#solutions\nPayouts|#payouts"));
    $footerVerticalsLinks = parseFooterLinks(setting('footer_verticals_links', "Dating CPA|#\nCasino iGaming|#\nFinance Offers|#\nSOI / DOI Flows|#\nNutra & Health|#"));
    $paidSum = 0;
    try {
        $paidSum = db()->query("SELECT SUM(amount) FROM payment_requests WHERE status='paid'")->fetchColumn() ?: 0;
    } catch (Throwable $e) {
        $paidSum = 0;
    }
    $totalPaidAff = floor(35000 + (float)$paidSum);
} else {
    $siteName = 'Mailszo'; $siteUrl = ''; $logoPath = ''; $loginLogoPath = '';
    $totalPaidAff = 35000;
    $faviconPath = ''; $landingTerms = ''; $landingPrivacy = '';
    $landingTheme = 'light';
    $footerDesc = 'Global performance & affiliate network. Connecting top advertisers with the world\'s best affiliates since 2023.';
    $footerCopyright = 'All Rights Reserved. | mailszo.com Performance Affiliate Network';
    $footerPoweredBy = '';
    $footerSocialTg = 'https://t.me/contotis'; $footerSocialLi = '#'; $footerSocialTw = '#'; $footerSocialFb = '#';
    $siteSlug = 'mailszo.com';
    $footerEmail = 'support@mailszo.com'; $footerTelegram = '@contotis'; $footerLocation = 'London, England';
    $footerPlatformLinks  = parseFooterLinks("Sign Up|/register\nLogin|/login\nPlatform|#platform\nSolutions|#solutions\nPayouts|#payouts");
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
<?php if (class_exists('SeoManager')) SeoManager::renderHead($siteName . ' – Performance Affiliate & CPA Network', $footerDesc ?? '', '/'); else { ?>
<title><?= htmlspecialchars($siteName) ?> – Performance Affiliate & CPA Network</title>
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
<link href="https://fonts.googleapis.com/css2?family=Instrument+Serif:ital@0;1&family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --ink:#0f172a;
  --ink-2:#334155;
  --muted:#64748b;
  --paper:#fafaf9;
  --surface:#ffffff;
  --surface-2:#f4f4f2;
  --line:rgba(15,23,42,0.09);
  --line-strong:rgba(15,23,42,0.16);
  --emerald:#059669;
  --emerald-dark:#047857;
  --emerald-soft:#ecfdf5;
  --gold:#d97706;
  --gold-soft:#fffbeb;
  --teal:#0d9488;
  --shadow-card:0 1px 2px rgba(15,23,42,0.04), 0 18px 40px -18px rgba(15,23,42,0.12);
  --shadow-3d:0 36px 80px -20px rgba(15,23,42,0.18), 0 12px 26px -10px rgba(15,23,42,0.08), inset 0 1px 0 rgba(255,255,255,0.9);
  --shadow-bento-hover:0 28px 56px -18px rgba(15,23,42,0.16), 0 6px 16px -6px rgba(5,150,105,0.10);
}

html{scroll-behavior:smooth;color-scheme:light}
body{
  font-family:'Inter',system-ui,-apple-system,sans-serif;
  background:var(--paper);
  color:var(--ink);
  line-height:1.6;
  overflow-x:hidden;
  -webkit-font-smoothing:antialiased;
}
h1,h2,h3,h4,.brand-name{font-family:'Plus Jakarta Sans','Inter',sans-serif}
.serif-accent{
  font-family:'Instrument Serif',Georgia,serif;
  font-style:italic;font-weight:400;
  color:var(--emerald);letter-spacing:0;
}
a{text-decoration:none;color:inherit}
button{font-family:inherit}

/* ── TOP ANNOUNCEMENT BAR ── */
.top-strip{
  background:var(--ink);color:#e2e8f0;
  font-size:12.5px;font-weight:500;
  padding:9px 20px;text-align:center;
  display:flex;align-items:center;justify-content:center;gap:12px;flex-wrap:wrap;
}
.strip-pill{
  background:rgba(16,185,129,0.18);color:#6ee7b7;
  border:1px solid rgba(16,185,129,0.35);
  border-radius:999px;padding:2px 9px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;
}
.top-strip a{color:#ffffff;font-weight:600;text-decoration:underline;text-underline-offset:3px}

/* ── ARCHITECTURAL HEADER ── */
.site-header{
  position:sticky;top:0;z-index:900;
  background:rgba(250,250,249,0.88);
  backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);
  border-bottom:1px solid var(--line);
  transition:box-shadow .25s ease, background-color .25s ease;
}
.site-header.scrolled{
  background:rgba(255,255,255,0.96);
  box-shadow:0 10px 30px -14px rgba(15,23,42,0.10);
}
.header-inner{
  max-width:1240px;margin:0 auto;height:72px;padding:0 24px;
  display:flex;align-items:center;justify-content:space-between;gap:24px;
}
.brand-link{display:inline-flex;align-items:center;gap:10px;flex-shrink:0}
.brand-mark{
  width:34px;height:34px;border-radius:10px;
  background:var(--ink);color:#fff;
  display:inline-flex;align-items:center;justify-content:center;
  font-family:'Plus Jakarta Sans',sans-serif;font-weight:800;font-size:16px;
  box-shadow:0 6px 14px -4px rgba(15,23,42,0.35), inset 0 1px 0 rgba(255,255,255,0.22);
  position:relative;
}
.brand-mark::after{
  content:'';position:absolute;bottom:5px;right:5px;width:6px;height:6px;border-radius:50%;background:#10b981;
}
.brand-name{font-size:20px;font-weight:800;letter-spacing:-0.03em;color:var(--ink)}
.nav-menu{display:flex;align-items:center;gap:4px;list-style:none}
.nav-menu a{
  font-size:14px;font-weight:500;color:var(--ink-2);
  padding:8px 14px;border-radius:10px;transition:color .2s, background-color .2s;
}
.nav-menu a:hover{color:var(--ink);background:rgba(15,23,42,0.05)}
.header-cta{display:flex;align-items:center;gap:10px}

/* ── BUTTONS ── */
.btn{
  display:inline-flex;align-items:center;justify-content:center;gap:8px;
  padding:10px 20px;border-radius:11px;font-size:14px;font-weight:600;
  border:1px solid transparent;cursor:pointer;white-space:nowrap;
  transition:transform .2s cubic-bezier(.22,1,.36,1), box-shadow .2s ease, background-color .2s ease, border-color .2s ease;
}
.btn-ink{
  background:var(--ink);color:#ffffff;
  box-shadow:0 10px 20px -8px rgba(15,23,42,0.45), 0 2px 0 #020617;
}
.btn-ink:hover{transform:translateY(-2px);background:#1e293b;box-shadow:0 14px 28px -8px rgba(15,23,42,0.5), 0 4px 0 #020617}
.btn-emerald{
  background:linear-gradient(180deg,#10b981 0%,#059669 100%);color:#ffffff;
  box-shadow:0 10px 22px -6px rgba(5,150,105,0.45), 0 2px 0 #047857, inset 0 1px 0 rgba(255,255,255,0.3);
}
.btn-emerald:hover{transform:translateY(-2px);box-shadow:0 16px 30px -6px rgba(5,150,105,0.52), 0 4px 0 #047857}
.btn-outline{
  background:#ffffff;color:var(--ink);border-color:var(--line-strong);
  box-shadow:0 2px 6px rgba(15,23,42,0.04);
}
.btn-outline:hover{transform:translateY(-2px);border-color:var(--ink);box-shadow:0 8px 18px -6px rgba(15,23,42,0.12)}
.btn-ghost{background:transparent;color:var(--ink-2)}
.btn-ghost:hover{color:var(--ink);background:rgba(15,23,42,0.05)}
.btn-lg{padding:14px 28px;font-size:15px;border-radius:12px}

.mobile-toggle{
  display:none;flex-direction:column;gap:5px;
  background:#fff;border:1px solid var(--line-strong);border-radius:10px;padding:9px;cursor:pointer;
}
.mobile-toggle span{width:20px;height:2px;background:var(--ink);border-radius:2px}

/* ── CENTERED EDITORIAL HERO + 3D COMMAND DECK ── */
.hero-section{
  position:relative;overflow:hidden;
  padding:74px 24px 92px;
  background:
    radial-gradient(ellipse 75% 48% at 50% 0%, rgba(5,150,105,0.08) 0%, transparent 70%),
    radial-gradient(ellipse 40% 35% at 88% 22%, rgba(217,119,6,0.06) 0%, transparent 70%),
    var(--paper);
  border-bottom:1px solid var(--line);
}
.hero-dot-bg{
  position:absolute;inset:0;pointer-events:none;
  background-image:radial-gradient(rgba(15,23,42,0.08) 1px, transparent 1px);
  background-size:28px 28px;
  mask-image:radial-gradient(ellipse 78% 60% at 50% 20%, #000 30%, transparent 100%);
}
.hero-inner{max-width:1180px;margin:0 auto;position:relative;z-index:1}
.hero-copy{text-align:center;max-width:800px;margin:0 auto 52px}
.eyebrow{
  display:inline-flex;align-items:center;gap:8px;
  background:#ffffff;border:1px solid var(--line-strong);
  border-radius:999px;padding:6px 15px;font-size:12.5px;font-weight:600;color:var(--ink-2);
  box-shadow:0 4px 12px -4px rgba(15,23,42,0.08);margin-bottom:22px;
}
.eyebrow-dot{width:8px;height:8px;border-radius:50%;background:var(--emerald);box-shadow:0 0 0 3px rgba(5,150,105,0.2)}
.hero-copy h1{
  font-size:clamp(40px,5.5vw,68px);font-weight:800;line-height:1.05;
  letter-spacing:-0.035em;color:var(--ink);margin-bottom:20px;
}
.hero-copy .serif-accent{font-size:1.12em;padding:0 4px}
.hero-copy p{
  font-size:17.5px;color:var(--muted);line-height:1.7;
  max-width:610px;margin:0 auto 30px;
}
.hero-actions{display:flex;justify-content:center;gap:12px;flex-wrap:wrap;margin-bottom:26px}
.hero-proof{
  display:flex;justify-content:center;align-items:center;gap:22px;flex-wrap:wrap;
  font-size:13px;color:var(--muted);font-weight:500;
}
.hero-proof span{display:inline-flex;align-items:center;gap:6px}
.hero-proof strong{color:var(--ink)}

/* ── 3D ARCHITECTURAL COMMAND DECK ── */
.deck-perspective{
  perspective:1800px;
  position:relative;
  max-width:1060px;margin:0 auto;
  padding:14px 12px 26px;
}
.deck-3d{
  --rx:7deg;--ry:0deg;
  transform-style:preserve-3d;
  transform:rotateX(var(--rx)) rotateY(var(--ry));
  transition:transform .3s cubic-bezier(.22,1,.36,1);
  background:#ffffff;
  border:1px solid rgba(15,23,42,0.11);
  border-radius:24px;
  box-shadow:var(--shadow-3d);
  overflow:visible;
  position:relative;
}
.deck-bar{
  display:flex;align-items:center;justify-content:space-between;
  padding:14px 20px;border-bottom:1px solid var(--line);
  background:#fafaf9;border-radius:24px 24px 0 0;
}
.deck-dots{display:flex;align-items:center;gap:7px}
.deck-dots i{width:10px;height:10px;border-radius:50%;display:block}
.deck-url{
  background:#ffffff;border:1px solid var(--line);border-radius:8px;
  padding:5px 16px;font-size:12px;color:var(--muted);font-weight:500;
}
.deck-live{
  display:inline-flex;align-items:center;gap:6px;font-size:11.5px;font-weight:700;
  color:var(--emerald-dark);background:var(--emerald-soft);padding:4px 11px;border-radius:999px;
}
.deck-body{
  display:grid;grid-template-columns:200px 1fr 270px;gap:0;
}
.deck-sidebar{
  padding:20px 16px;border-right:1px solid var(--line);background:#fcfcfb;
  border-radius:0 0 0 24px;display:flex;flex-direction:column;gap:6px;
}
.side-item{
  padding:9px 12px;border-radius:10px;font-size:12.5px;font-weight:600;color:var(--muted);
  display:flex;align-items:center;justify-content:space-between;
}
.side-item.active{background:var(--ink);color:#fff}
.side-badge{font-size:10.5px;background:rgba(16,185,129,0.2);color:#10b981;padding:1px 7px;border-radius:999px}
.deck-main{padding:22px}
.deck-kpi-row{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:18px}
.d-kpi{
  background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:14px;
}
.d-kpi-l{font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.d-kpi-v{font-family:'Plus Jakarta Sans',sans-serif;font-size:21px;font-weight:800;color:var(--ink);margin-top:4px}
.d-kpi-d{font-size:11px;font-weight:600;color:var(--emerald);margin-top:2px}
.deck-chart{
  background:var(--paper);border:1px solid var(--line);border-radius:16px;padding:16px;
}
.deck-chart-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;font-size:12px;font-weight:600;color:var(--ink-2)}
.deck-right{
  padding:20px;border-left:1px solid var(--line);background:#fcfcfb;border-radius:0 0 24px 0;
  display:flex;flex-direction:column;gap:12px;
}
.deck-right-title{font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
.camp-item{
  background:#ffffff;border:1px solid var(--line);border-radius:12px;padding:11px 12px;
  display:flex;flex-direction:column;gap:5px;
}
.camp-top{display:flex;justify-content:space-between;align-items:center;font-size:12px;font-weight:700;color:var(--ink)}
.camp-bot{display:flex;justify-content:space-between;align-items:center;font-size:11px;color:var(--muted)}
.tag-live{background:var(--emerald-soft);color:var(--emerald-dark);padding:2px 8px;border-radius:999px;font-weight:700;font-size:10px}
.tag-pend{background:var(--gold-soft);color:#b45309;padding:2px 8px;border-radius:999px;font-weight:700;font-size:10px}

/* Floating 3D Architectural Callouts */
.callout-3d{
  position:absolute;
  background:#ffffff;border:1px solid rgba(15,23,42,0.10);
  border-radius:16px;padding:13px 16px;
  box-shadow:0 24px 48px -12px rgba(15,23,42,0.22), 0 4px 12px rgba(15,23,42,0.06);
  transform:translateZ(48px);
  display:flex;align-items:center;gap:12px;z-index:4;
}
.callout-left{left:-26px;bottom:28px}
.callout-right{right:-26px;top:68px}
.callout-ico{
  width:38px;height:38px;border-radius:11px;display:flex;align-items:center;justify-content:center;
  font-size:16px;font-weight:800;flex-shrink:0;
}
.callout-ico.em{background:var(--emerald);color:#fff}
.callout-ico.dk{background:var(--ink);color:#fff}
.callout-lbl{font-size:10.5px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.callout-val{font-family:'Plus Jakarta Sans',sans-serif;font-size:15.5px;font-weight:800;color:var(--ink)}

/* ── METRICS BAR ── */
.metrics-strip{
  background:#ffffff;border-bottom:1px solid var(--line);padding:34px 24px;
}
.metrics-grid{
  max-width:1200px;margin:0 auto;
  display:grid;grid-template-columns:repeat(5,1fr);gap:20px;text-align:center;
}
.m-cell{padding:8px;border-right:1px solid var(--line)}
.m-cell:last-child{border-right:none}
.m-val{font-family:'Plus Jakarta Sans',sans-serif;font-size:32px;font-weight:800;color:var(--ink);line-height:1.1}
.m-val span{color:var(--emerald)}
.m-lbl{font-size:13px;color:var(--muted);font-weight:500;margin-top:4px}

/* ── SECTIONS ── */
.sec{padding:92px 24px}
.sec-white{background:#ffffff;border-top:1px solid var(--line);border-bottom:1px solid var(--line)}
.wrap{max-width:1200px;margin:0 auto}
.sec-head{max-width:660px;margin-bottom:48px}
.sec-head.center{text-align:center;margin-left:auto;margin-right:auto}
.kicker{
  display:inline-block;font-size:12px;font-weight:700;text-transform:uppercase;
  letter-spacing:.08em;color:var(--emerald);margin-bottom:10px;
}
.sec-head h2{
  font-size:clamp(30px,3.8vw,46px);font-weight:800;line-height:1.1;
  letter-spacing:-0.03em;color:var(--ink);margin-bottom:14px;
}
.sec-head p{font-size:16.5px;color:var(--muted);line-height:1.7}

/* Scroll reveal (compositor-safe + progressive enhancement) */
@media (prefers-reduced-motion: no-preference){
  @supports ((animation-timeline: view()) and (animation-range: entry)){
    @keyframes rise-in{
      from{opacity:0;transform:translate3d(0,26px,0)}
      to{opacity:1;transform:translate3d(0,0,0)}
    }
    .reveal{
      animation:rise-in auto ease-out both;
      animation-timeline:view();
      animation-range:entry 0% entry 28%;
    }
  }
}
.reveal-fb{opacity:0;transform:translate3d(0,22px,0);transition:opacity .5s ease, transform .5s cubic-bezier(.22,1,.36,1)}
.reveal-fb.in{opacity:1;transform:translate3d(0,0,0)}

/* ── 12-COLUMN ASYMMETRIC 3D BENTO GRID ── */
.bento-grid{
  display:grid;grid-template-columns:repeat(12,1fr);gap:20px;perspective:1400px;
}
.bento{
  --rx:0deg;--ry:0deg;
  background:#ffffff;border:1px solid var(--line);border-radius:22px;padding:30px;
  box-shadow:var(--shadow-card);
  transform-style:preserve-3d;
  transform:rotateX(var(--rx)) rotateY(var(--ry));
  transition:transform .24s cubic-bezier(.22,1,.36,1), box-shadow .25s ease, border-color .25s ease;
  display:flex;flex-direction:column;justify-content:space-between;gap:22px;
}
.bento:hover{border-color:rgba(5,150,105,0.32);box-shadow:var(--shadow-bento-hover)}
.span-7{grid-column:span 7}
.span-5{grid-column:span 5}
.span-6{grid-column:span 6}
.bento-tag{
  display:inline-flex;align-items:center;gap:6px;width:fit-content;
  background:var(--surface-2);border:1px solid var(--line);
  border-radius:999px;padding:4px 12px;font-size:11.5px;font-weight:700;color:var(--ink-2);
  margin-bottom:14px;
}
.bento h3{font-size:21px;font-weight:800;letter-spacing:-0.02em;color:var(--ink);margin-bottom:8px}
.bento p{font-size:14.5px;color:var(--muted);line-height:1.68}

.bento-ui{
  background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:16px;
}
.latency-row{display:flex;align-items:center;gap:12px;margin-bottom:10px;font-size:12px;font-weight:600}
.latency-row:last-child{margin-bottom:0}
.latency-lbl{width:92px;color:var(--ink-2);flex-shrink:0}
.latency-bar{flex:1;height:8px;background:#e2e8f0;border-radius:999px;overflow:hidden}
.latency-fill{height:100%;border-radius:999px;background:linear-gradient(90deg,var(--emerald),var(--teal))}
.latency-val{width:46px;text-align:right;color:var(--emerald-dark)}

.geo-pills{display:flex;flex-wrap:wrap;gap:8px}
.geo-pill{
  background:#ffffff;border:1px solid var(--line);border-radius:10px;
  padding:8px 12px;font-size:12px;font-weight:600;color:var(--ink-2);
  display:inline-flex;align-items:center;gap:6px;
}
.geo-pill strong{color:var(--emerald-dark)}

.pay-rails{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}
.rail-chip{
  background:#ffffff;border:1px solid var(--line);border-radius:12px;padding:12px;
  text-align:center;font-size:13px;font-weight:700;color:var(--ink);
}
.rail-chip span{display:block;font-size:11px;font-weight:500;color:var(--muted);margin-top:2px}

/* ── INTERACTIVE ROLE SWITCHER (AFFILIATES / ADVERTISERS) ── */
.role-tabs{
  display:inline-flex;background:var(--surface-2);border:1px solid var(--line);
  border-radius:14px;padding:5px;gap:4px;margin:0 auto 38px;
}
.role-tab{
  padding:10px 24px;border-radius:10px;border:none;background:transparent;
  font-size:14px;font-weight:700;color:var(--muted);cursor:pointer;
  transition:background-color .2s, color .2s, box-shadow .2s;
}
.role-tab[aria-selected="true"]{
  background:#ffffff;color:var(--ink);
  box-shadow:0 4px 12px -4px rgba(15,23,42,0.15);
}
.role-panel{
  display:grid;grid-template-columns:repeat(3,1fr);gap:20px;
}
.role-panel[hidden]{display:none}
.role-card{
  background:var(--paper);border:1px solid var(--line);border-radius:18px;padding:26px;
  transition:transform .2s ease, border-color .2s ease;
}
.role-card:hover{transform:translateY(-4px);border-color:rgba(5,150,105,0.3)}
.role-num{
  display:inline-flex;align-items:center;justify-content:center;
  width:34px;height:34px;border-radius:9px;background:var(--emerald-soft);color:var(--emerald-dark);
  font-size:13px;font-weight:800;margin-bottom:14px;
}
.role-card h3{font-size:17px;font-weight:700;margin-bottom:8px;color:var(--ink)}
.role-card p{font-size:14px;color:var(--muted);line-height:1.65}

/* ── 4-STEP PROCESS TIMELINE ── */
.process-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:20px}
.proc-step{
  background:#ffffff;border:1px solid var(--line);border-radius:20px;padding:28px 24px;
  box-shadow:var(--shadow-card);position:relative;
  transition:transform .25s ease, box-shadow .25s ease;
}
.proc-step:hover{transform:translateY(-5px);box-shadow:var(--shadow-bento-hover)}
.proc-n{
  font-family:'Instrument Serif',Georgia,serif;font-style:italic;
  font-size:38px;line-height:1;color:var(--emerald);margin-bottom:14px;display:block;
}
.proc-step h3{font-size:17px;font-weight:700;margin-bottom:8px;color:var(--ink)}
.proc-step p{font-size:14px;color:var(--muted);line-height:1.65}

/* ── REVIEWS ── */
.reviews-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:20px}
.rev-card{
  background:#ffffff;border:1px solid var(--line);border-radius:20px;padding:28px;
  box-shadow:var(--shadow-card);display:flex;flex-direction:column;justify-content:space-between;gap:20px;
}
.rev-stars{color:var(--gold);font-size:15px;letter-spacing:2px;margin-bottom:12px}
.rev-text{font-size:14.5px;color:var(--ink-2);line-height:1.7}
.rev-meta{display:flex;align-items:center;gap:12px;padding-top:16px;border-top:1px solid var(--line)}
.rev-av{
  width:40px;height:40px;border-radius:50%;background:var(--ink);color:#fff;
  font-weight:700;font-size:13px;display:flex;align-items:center;justify-content:center;
}
.rev-name{font-size:14px;font-weight:700;color:var(--ink)}
.rev-role{font-size:12.5px;color:var(--muted)}

/* ── OBSIDIAN 3D CONTRAST CTA ── */
.cta-wrap{padding:36px 24px 96px}
.cta-box{
  max-width:1200px;margin:0 auto;
  background:radial-gradient(ellipse 65% 80% at 85% 0%, rgba(16,185,129,0.22) 0%, transparent 65%), var(--ink);
  color:#ffffff;border-radius:28px;padding:64px 48px;
  display:grid;grid-template-columns:1.25fr 0.75fr;gap:36px;align-items:center;
  box-shadow:0 36px 72px -18px rgba(15,23,42,0.42), inset 0 1px 0 rgba(255,255,255,0.12);
}
.cta-box h2{font-size:clamp(28px,3.6vw,44px);font-weight:800;line-height:1.1;letter-spacing:-0.03em;margin-bottom:14px}
.cta-box p{font-size:16px;color:#cbd5e1;line-height:1.7;max-width:540px}
.cta-right{display:flex;flex-direction:column;gap:12px;align-items:stretch}
.cta-right .btn{width:100%}
.btn-dark-outline{
  background:rgba(255,255,255,0.08);color:#fff;border:1px solid rgba(255,255,255,0.22);
}
.btn-dark-outline:hover{background:rgba(255,255,255,0.14);transform:translateY(-2px)}

/* ── FOOTER ── */
footer{background:#ffffff;border-top:1px solid var(--line);padding:68px 24px 36px}
.footer-grid{
  max-width:1200px;margin:0 auto 44px;
  display:grid;grid-template-columns:1.5fr 1fr 1fr 1.2fr;gap:36px;
}
.footer-desc{font-size:14px;color:var(--muted);line-height:1.7;max-width:310px;margin:14px 0 20px}
.social-row{display:flex;gap:10px}
.soc-btn{
  width:36px;height:36px;border-radius:10px;background:var(--paper);border:1px solid var(--line);
  display:inline-flex;align-items:center;justify-content:center;color:var(--ink-2);
  transition:background-color .2s, color .2s, border-color .2s, transform .2s;
}
.soc-btn:hover{background:var(--ink);color:#fff;border-color:var(--ink);transform:translateY(-2px)}
footer h4{font-size:12.5px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:var(--ink);margin-bottom:16px}
.f-links{list-style:none;display:flex;flex-direction:column;gap:10px}
.f-links a{font-size:14px;color:var(--muted);transition:color .2s}
.f-links a:hover{color:var(--emerald)}
.footer-bottom{
  max-width:1200px;margin:0 auto;padding-top:24px;border-top:1px solid var(--line);
  display:flex;flex-direction:column;align-items:center;gap:12px;text-align:center;
}
.legal-row{display:flex;justify-content:center;gap:18px;flex-wrap:wrap}
.legal-row a{font-size:13px;color:var(--muted)}
.legal-row a:hover{color:var(--ink)}
.copy-line{font-size:13px;color:var(--muted)}

/* ── RESPONSIVE ── */
@media (max-width:1024px){
  .deck-body{grid-template-columns:1fr}
  .deck-sidebar,.deck-right{border:none;border-top:1px solid var(--line);border-radius:0}
  .deck-sidebar{display:none}
  .callout-3d{display:none}
  .metrics-grid{grid-template-columns:repeat(3,1fr)}
  .m-cell{border-right:none}
  .span-7,.span-5,.span-6{grid-column:span 12}
  .role-panel,.reviews-grid{grid-template-columns:1fr}
  .process-grid{grid-template-columns:repeat(2,1fr)}
  .cta-box{grid-template-columns:1fr;padding:44px 30px}
  .footer-grid{grid-template-columns:repeat(2,1fr)}
}
@media (max-width:768px){
  .nav-menu,.header-cta{display:none}
  .mobile-toggle{display:flex}
  .site-header.open .nav-menu{
    display:flex;flex-direction:column;position:absolute;top:72px;left:0;right:0;
    background:#ffffff;border-bottom:1px solid var(--line);padding:14px 24px;
    box-shadow:0 20px 40px rgba(15,23,42,0.12);
  }
  .site-header.open .header-cta{
    display:flex;position:absolute;top:276px;left:0;right:0;
    background:#ffffff;border-bottom:1px solid var(--line);padding:14px 24px;justify-content:center;
  }
  .deck-3d{transform:none!important}
  .deck-kpi-row{grid-template-columns:1fr}
  .metrics-grid{grid-template-columns:repeat(2,1fr)}
  .pay-rails{grid-template-columns:repeat(2,1fr)}
  .process-grid,.footer-grid{grid-template-columns:1fr}
}
</style>
</head>
<body>

<!-- Top Status Strip -->
<div class="top-strip">
  <span class="strip-pill">Live</span>
  <span>Weekly USDT, Wire &amp; Wise payouts active across 190+ GEOs &mdash; <a href="/register">Apply in 60 seconds &rarr;</a></span>
</div>

<!-- Architectural Header -->
<header class="site-header" id="siteHeader">
  <div class="header-inner">
    <a href="/" class="brand-link">
      <?php if ($navLogo): ?>
        <img src="<?= htmlspecialchars($navLogo) ?>" alt="<?= htmlspecialchars($siteName) ?>" style="max-height:36px;width:auto;display:block">
      <?php else: ?>
        <span class="brand-mark" aria-hidden="true"><?= htmlspecialchars(strtoupper(substr($siteName, 0, 1))) ?></span>
        <span class="brand-name"><?= htmlspecialchars($siteName) ?></span>
      <?php endif; ?>
    </a>

    <nav aria-label="Primary">
      <ul class="nav-menu" id="navMenu">
        <li><a href="#platform">Platform</a></li>
        <li><a href="#solutions">Solutions</a></li>
        <li><a href="#how-it-works">How It Works</a></li>
        <li><a href="#payouts">Payouts</a></li>
        <li><a href="#reviews">Reviews</a></li>
      </ul>
    </nav>

    <div class="header-cta">
      <a href="/login" class="btn btn-ghost">Sign In</a>
      <a href="/register" class="btn btn-ink">Join <?= htmlspecialchars($siteName) ?></a>
    </div>

    <button type="button" class="mobile-toggle" id="mobileToggle" aria-label="Toggle navigation" aria-expanded="false">
      <span></span><span></span><span></span>
    </button>
  </div>
</header>

<main>
  <!-- CENTERED EDITORIAL HERO + 3D COMMAND DECK -->
  <section class="hero-section">
    <div class="hero-dot-bg" aria-hidden="true"></div>
    <div class="hero-inner">
      <div class="hero-copy">
        <div class="eyebrow">
          <span class="eyebrow-dot" aria-hidden="true"></span>
          <span>Enterprise CPA &amp; Performance Affiliate Infrastructure</span>
        </div>

        <h1>
          Performance marketing, <span class="serif-accent">engineered</span> for higher payouts.
        </h1>

        <p>
          <?= htmlspecialchars($siteName) ?> gives media buyers and direct advertisers real-time S2S tracking, AI-powered Smartlinks, built-in fraud defense, and reliable weekly payouts on one crisp platform.
        </p>

        <div class="hero-actions">
          <a href="/register" class="btn btn-emerald btn-lg">Start as an Affiliate &rarr;</a>
          <a href="/register?role=advertiser" class="btn btn-outline btn-lg">Partner as Advertiser</a>
        </div>

        <div class="hero-proof">
          <span>&#10003; <strong>$<?= number_format($totalPaidAff) ?>+</strong> paid to partners</span>
          <span>&#10003; <strong>300+</strong> direct CPA &amp; CPL offers</span>
          <span>&#10003; <strong>&lt;15ms</strong> global redirect speed</span>
        </div>
      </div>

      <!-- Full-Width 3D Perspective Command Center -->
      <div class="deck-perspective" id="deckStage">
        <div class="deck-3d" id="deckCard">
          <div class="deck-bar">
            <div class="deck-dots" aria-hidden="true">
              <i style="background:#ef4444"></i>
              <i style="background:#f59e0b"></i>
              <i style="background:#10b981"></i>
            </div>
            <div class="deck-url">console.<?= htmlspecialchars(strtolower(str_replace(' ', '', $siteName))) ?>/dashboard</div>
            <span class="deck-live">&#9679; Real-Time Sync</span>
          </div>

          <div class="deck-body">
            <!-- Left Mini Sidebar -->
            <aside class="deck-sidebar" aria-hidden="true">
              <div class="side-item active"><span>Overview</span><span class="side-badge">Live</span></div>
              <div class="side-item"><span>Offers</span><span>312</span></div>
              <div class="side-item"><span>Smartlinks</span><span>AI</span></div>
              <div class="side-item"><span>Conversions</span><span>5.1K</span></div>
              <div class="side-item"><span>Postbacks</span><span>99.9%</span></div>
              <div class="side-item"><span>Payouts</span><span>Weekly</span></div>
            </aside>

            <!-- Center Telemetry -->
            <div class="deck-main">
              <div class="deck-kpi-row">
                <div class="d-kpi">
                  <div class="d-kpi-l">Net Revenue</div>
                  <div class="d-kpi-v">$48,218</div>
                  <div class="d-kpi-d">&#8593; +24.6% this week</div>
                </div>
                <div class="d-kpi">
                  <div class="d-kpi-l">Conversions</div>
                  <div class="d-kpi-v">5,142</div>
                  <div class="d-kpi-d">CR 4.38% avg</div>
                </div>
                <div class="d-kpi">
                  <div class="d-kpi-l">Avg EPC</div>
                  <div class="d-kpi-v">$1.62</div>
                  <div class="d-kpi-d">&#8593; +31% Smartlink</div>
                </div>
              </div>

              <div class="deck-chart">
                <div class="deck-chart-head">
                  <span>Live Conversion Revenue</span>
                  <span style="color:var(--emerald)">+34.2% vs prior 7d</span>
                </div>
                <svg viewBox="0 0 420 110" fill="none" style="width:100%;height:110px;display:block" aria-hidden="true">
                  <defs>
                    <linearGradient id="mzArea" x1="0" y1="0" x2="0" y2="1">
                      <stop offset="0%" stop-color="#059669" stop-opacity="0.24"/>
                      <stop offset="100%" stop-color="#059669" stop-opacity="0.01"/>
                    </linearGradient>
                  </defs>
                  <line x1="0" y1="30" x2="420" y2="30" stroke="rgba(15,23,42,0.06)" stroke-dasharray="4 4"/>
                  <line x1="0" y1="65" x2="420" y2="65" stroke="rgba(15,23,42,0.06)" stroke-dasharray="4 4"/>
                  <path d="M0 92 L60 78 L120 70 L180 54 L240 44 L300 32 L360 20 L420 12 L420 110 L0 110 Z" fill="url(#mzArea)"/>
                  <path d="M0 92 L60 78 L120 70 L180 54 L240 44 L300 32 L360 20 L420 12" stroke="#059669" stroke-width="2.75" stroke-linecap="round" stroke-linejoin="round"/>
                  <circle cx="180" cy="54" r="4" fill="#059669" stroke="#fff" stroke-width="2"/>
                  <circle cx="300" cy="32" r="4" fill="#059669" stroke="#fff" stroke-width="2"/>
                  <circle cx="420" cy="12" r="5" fill="#0f172a" stroke="#fff" stroke-width="2"/>
                </svg>
              </div>
            </div>

            <!-- Right Live Offers Feed -->
            <div class="deck-right">
              <div class="deck-right-title">Top Performing Offers</div>
              <?php foreach (array_slice($topCampaigns, 0, 3) as $tc): ?>
              <div class="camp-item">
                <div class="camp-top">
                  <span><?= htmlspecialchars($tc['name']) ?></span>
                  <span style="color:var(--emerald-dark)"><?= htmlspecialchars($tc['payout']) ?></span>
                </div>
                <div class="camp-bot">
                  <span>Instant S2S</span>
                  <span class="<?= $tc['status'] === 'active' ? 'tag-live' : 'tag-pend' ?>"><?= ucfirst($tc['status']) ?></span>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
          </div>

          <!-- Floating 3D Architectural Callouts -->
          <div class="callout-3d callout-left">
            <div class="callout-ico em" aria-hidden="true">&#10003;</div>
            <div>
              <div class="callout-lbl">Weekly Settlement</div>
              <div class="callout-val">$2,840.00 Sent (USDT)</div>
            </div>
          </div>

          <div class="callout-3d callout-right">
            <div class="callout-ico dk" aria-hidden="true">AI</div>
            <div>
              <div class="callout-lbl">Fraud Shield</div>
              <div class="callout-val">99.4% Clean Traffic</div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- METRICS STRIP -->
  <section class="metrics-strip" aria-label="Network metrics">
    <div class="metrics-grid reveal">
      <div class="m-cell">
        <div class="m-val">$<?= number_format($totalPaidAff) ?><span>+</span></div>
        <div class="m-lbl">Paid to Affiliates</div>
      </div>
      <div class="m-cell">
        <div class="m-val">5,000<span>+</span></div>
        <div class="m-lbl">Active Partners</div>
      </div>
      <div class="m-cell">
        <div class="m-val">300<span>+</span></div>
        <div class="m-lbl">Direct Campaigns</div>
      </div>
      <div class="m-cell">
        <div class="m-val">190<span>+</span></div>
        <div class="m-lbl">Supported GEOs</div>
      </div>
      <div class="m-cell">
        <div class="m-val">99.98<span>%</span></div>
        <div class="m-lbl">Tracking Uptime</div>
      </div>
    </div>
  </section>

  <!-- 12-COLUMN ASYMMETRIC 3D BENTO PLATFORM SECTION -->
  <section class="sec" id="platform">
    <div class="wrap">
      <div class="sec-head reveal">
        <span class="kicker">Platform Infrastructure</span>
        <h2>Everything you need to <span class="serif-accent">scale cleanly</span>.</h2>
        <p>Built from the ground up for serious affiliates and direct advertisers—fast, transparent, and engineered to protect every click.</p>
      </div>

      <div class="bento-grid">
        <article class="bento span-7 tilt-bento reveal">
          <div>
            <span class="bento-tag">S2S &amp; Cookieless Attribution</span>
            <h3>Sub-15ms Tracking &amp; Reliable Postbacks</h3>
            <p>Never lose a conversion to browser cookie limits. Use direct-linking JS SDKs or server-to-server postbacks with automatic retry queues.</p>
          </div>
          <div class="bento-ui">
            <div class="latency-row"><span class="latency-lbl">US East Edge</span><div class="latency-bar"><div class="latency-fill" style="width:94%"></div></div><span class="latency-val">11ms</span></div>
            <div class="latency-row"><span class="latency-lbl">EU Frankfurt</span><div class="latency-bar"><div class="latency-fill" style="width:91%"></div></div><span class="latency-val">13ms</span></div>
            <div class="latency-row"><span class="latency-lbl">APAC Edge</span><div class="latency-bar"><div class="latency-fill" style="width:86%"></div></div><span class="latency-val">16ms</span></div>
          </div>
        </article>

        <article class="bento span-5 tilt-bento reveal">
          <div>
            <span class="bento-tag">AI Smartlinks</span>
            <h3>Auto-EPC Traffic Routing</h3>
            <p>One link monetizes 100% of your global traffic—dynamically matching each user by GEO, OS, carrier, and live conversion rate.</p>
          </div>
          <div class="bento-ui">
            <div class="geo-pills">
              <span class="geo-pill">US Dating <strong>$9.40</strong></span>
              <span class="geo-pill">DE iGaming <strong>$44.00</strong></span>
              <span class="geo-pill">UK Finance <strong>$19.50</strong></span>
              <span class="geo-pill">CA Nutra <strong>$32.00</strong></span>
            </div>
          </div>
        </article>

        <article class="bento span-5 tilt-bento reveal">
          <div>
            <span class="bento-tag">In-House Protection</span>
            <h3>Real-Time Fraud &amp; Proxy Shield</h3>
            <p>Automatic VPN, Tor, datacenter, and CTIT anomaly filtering protects advertiser budgets and keeps your private payout bumps intact.</p>
          </div>
          <div class="bento-ui" style="display:flex;align-items:center;justify-content:space-between;gap:14px">
            <div>
              <div style="font-size:11px;font-weight:700;text-transform:uppercase;color:var(--muted)">Traffic Quality Score</div>
              <div style="font-family:'Plus Jakarta Sans',sans-serif;font-size:28px;font-weight:800;color:var(--emerald-dark)">99.4 / 100</div>
            </div>
            <span class="tag-live" style="font-size:12px;padding:6px 12px">Protected 24/7</span>
          </div>
        </article>

        <article class="bento span-7 tilt-bento reveal" id="payouts">
          <div>
            <span class="bento-tag">Global Settlement Rails</span>
            <h3>Fast, On-Time Weekly Payouts</h3>
            <p>Withdraw on schedule with transparent invoices, multi-currency support, and zero hidden processing delays.</p>
          </div>
          <div class="bento-ui">
            <div class="pay-rails">
              <div class="rail-chip">USDT<span>TRC-20 / ERC-20</span></div>
              <div class="rail-chip">Bank Wire<span>SWIFT / SEPA</span></div>
              <div class="rail-chip">Wise<span>Low-fee FX</span></div>
              <div class="rail-chip">PayPal<span>Fast Wallet</span></div>
              <div class="rail-chip">Payoneer<span>Global Card</span></div>
              <div class="rail-chip">Paxum<span>Direct Payout</span></div>
            </div>
          </div>
        </article>
      </div>
    </div>
  </section>

  <!-- INTERACTIVE SOLUTIONS SWITCHER -->
  <section class="sec sec-white" id="solutions">
    <div class="wrap">
      <div class="sec-head center reveal">
        <span class="kicker">Tailored Solutions</span>
        <h2>Built for both sides of <span class="serif-accent">growth</span>.</h2>
        <p>Switch views to see how <?= htmlspecialchars($siteName) ?> powers high-volume affiliates and direct performance advertisers.</p>
      </div>

      <div style="text-align:center">
        <div class="role-tabs" role="tablist" aria-label="Account role benefits">
          <button type="button" class="role-tab" role="tab" id="tab-aff" aria-selected="true" aria-controls="panel-aff">For Affiliates</button>
          <button type="button" class="role-tab" role="tab" id="tab-adv" aria-selected="false" aria-controls="panel-adv">For Advertisers</button>
        </div>
      </div>

      <div class="role-panel" id="panel-aff" role="tabpanel" aria-labelledby="tab-aff">
        <div class="role-card">
          <span class="role-num">01</span>
          <h3>Direct Exclusive Offers</h3>
          <p>Access top-converting Dating, Finance, iGaming, and SOI/DOI offers with private payout bumps for consistent volume.</p>
        </div>
        <div class="role-card">
          <span class="role-num">02</span>
          <h3>5-Level SubID Pivot Reports</h3>
          <p>Break down clicks, leads, CR, and EPC by creative, placement, GEO, and device in real time—exportable in one click.</p>
        </div>
        <div class="role-card">
          <span class="role-num">03</span>
          <h3>Dedicated Telegram Managers</h3>
          <p>Work directly with experienced account managers who proactively optimize caps, landers, and custom payment terms.</p>
        </div>
      </div>

      <div class="role-panel" id="panel-adv" role="tabpanel" aria-labelledby="tab-adv" hidden>
        <div class="role-card">
          <span class="role-num">01</span>
          <h3>Vetted Traffic Sources</h3>
          <p>Every publisher is manually vetted and monitored continuously with strict compliance and anti-fraud scoring.</p>
        </div>
        <div class="role-card">
          <span class="role-num">02</span>
          <h3>Automated Cap &amp; Geo Controls</h3>
          <p>Set daily or monthly conversion caps, OS/carrier targeting, and instant overflow routing with zero wasted spend.</p>
        </div>
        <div class="role-card">
          <span class="role-num">03</span>
          <h3>Transparent Wallet &amp; Invoicing</h3>
          <p>Track campaign spend, reconciled conversions, and automated billing statements from a dedicated advertiser portal.</p>
        </div>
      </div>
    </div>
  </section>

  <!-- 4-STEP HOW IT WORKS -->
  <section class="sec" id="how-it-works">
    <div class="wrap">
      <div class="sec-head center reveal">
        <span class="kicker">Onboarding</span>
        <h2>Go live in <span class="serif-accent">four simple steps</span>.</h2>
        <p>Fast human approval, instant tracking links, and weekly settlements from day one.</p>
      </div>

      <div class="process-grid">
        <div class="proc-step reveal">
          <span class="proc-n">01</span>
          <h3>Apply Online</h3>
          <p>Complete our 60-second signup and get fast onboarding review within 24 hours.</p>
        </div>
        <div class="proc-step reveal">
          <span class="proc-n">02</span>
          <h3>Select Campaigns</h3>
          <p>Pick direct CPA offers or activate an AI Smartlink tailored to your traffic vertical.</p>
        </div>
        <div class="proc-step reveal">
          <span class="proc-n">03</span>
          <h3>Connect Postbacks</h3>
          <p>Integrate Voluum, RedTrack, Binom, or Keitaro in seconds with live S2S testing.</p>
        </div>
        <div class="proc-step reveal">
          <span class="proc-n">04</span>
          <h3>Withdraw Weekly</h3>
          <p>Receive on-time payouts via USDT, Wire, Wise, PayPal, Payoneer, or Paxum.</p>
        </div>
      </div>
    </div>
  </section>

  <!-- REVIEWS -->
  <section class="sec sec-white" id="reviews">
    <div class="wrap">
      <div class="sec-head center reveal">
        <span class="kicker">Partner Feedback</span>
        <h2>Trusted by <span class="serif-accent">media buying teams</span>.</h2>
        <p>Real results from affiliates and advertisers scaling daily volume on <?= htmlspecialchars($siteName) ?>.</p>
      </div>

      <div class="reviews-grid">
        <blockquote class="rev-card reveal">
          <div>
            <div class="rev-stars" aria-label="5 out of 5 stars">&#9733;&#9733;&#9733;&#9733;&#9733;</div>
            <p class="rev-text">"Moving our Tier-1 traffic to <?= htmlspecialchars($siteName) ?> lifted our net EPC by 28% in two weeks. The dashboard is fast, clean, and payouts never miss a Friday."</p>
          </div>
          <div class="rev-meta">
            <span class="rev-av">MV</span>
            <div>
              <div class="rev-name">Marcus V.</div>
              <div class="rev-role">Senior Media Buyer &middot; Berlin</div>
            </div>
          </div>
        </blockquote>

        <blockquote class="rev-card reveal">
          <div>
            <div class="rev-stars" aria-label="5 out of 5 stars">&#9733;&#9733;&#9733;&#9733;&#9733;</div>
            <p class="rev-text">"Their cookieless JS SDK and S2S postback reliability solved our attribution drop-offs immediately. Support on Telegram replies in minutes."</p>
          </div>
          <div class="rev-meta">
            <span class="rev-av" style="background:var(--emerald)">SK</span>
            <div>
              <div class="rev-name">Sarah K.</div>
              <div class="rev-role">Affiliate Director &middot; London</div>
            </div>
          </div>
        </blockquote>

        <blockquote class="rev-card reveal">
          <div>
            <div class="rev-stars" aria-label="5 out of 5 stars">&#9733;&#9733;&#9733;&#9733;&#9733;</div>
            <p class="rev-text">"As a direct advertiser, the real-time proxy and bot filtering saved our team hours of manual scrubbing while scaling clean EU conversions."</p>
          </div>
          <div class="rev-meta">
            <span class="rev-av" style="background:#0d9488">DR</span>
            <div>
              <div class="rev-name">Daniel R.</div>
              <div class="rev-role">Head of Acquisition &middot; Amsterdam</div>
            </div>
          </div>
        </blockquote>
      </div>
    </div>
  </section>

  <!-- HIGH-CONTRAST OBSIDIAN CTA -->
  <section class="cta-wrap">
    <div class="cta-box reveal">
      <div>
        <h2>Ready to scale with <?= htmlspecialchars($siteName) ?>?</h2>
        <p>Join thousands of performance marketers earning higher payouts with direct offers, AI Smartlinks, and reliable weekly settlements.</p>
      </div>
      <div class="cta-right">
        <a href="/register" class="btn btn-emerald btn-lg">Create Affiliate Account &rarr;</a>
        <a href="/register?role=advertiser" class="btn btn-dark-outline btn-lg">Apply as Advertiser</a>
      </div>
    </div>
  </section>
</main>

<!-- FOOTER -->
<footer id="contact">
  <div class="footer-grid">
    <div>
      <?php if ($navLogo): ?>
        <img src="<?= htmlspecialchars($navLogo) ?>" alt="<?= htmlspecialchars($siteName) ?>" style="max-height:40px;width:auto;display:block">
      <?php else: ?>
        <div class="brand-link">
          <span class="brand-mark" aria-hidden="true"><?= htmlspecialchars(strtoupper(substr($siteName, 0, 1))) ?></span>
          <span class="brand-name"><?= htmlspecialchars($siteName) ?></span>
        </div>
      <?php endif; ?>
      <p class="footer-desc"><?= htmlspecialchars($footerDesc) ?></p>
      <div class="social-row">
        <a href="<?= htmlspecialchars($footerSocialTg) ?>" target="_blank" rel="noopener noreferrer" class="soc-btn" title="Telegram" aria-label="Telegram"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg></a>
        <a href="<?= htmlspecialchars($footerSocialLi) ?>" class="soc-btn" title="LinkedIn" aria-label="LinkedIn"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 8a6 6 0 016 6v7h-4v-7a2 2 0 00-2-2 2 2 0 00-2 2v7h-4v-7a6 6 0 016-6z"/><rect x="2" y="9" width="4" height="12"/><circle cx="4" cy="4" r="2"/></svg></a>
        <a href="<?= htmlspecialchars($footerSocialTw) ?>" class="soc-btn" title="X / Twitter" aria-label="Twitter"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4l16 16M20 4L4 20"/></svg></a>
        <a href="<?= htmlspecialchars($footerSocialFb) ?>" class="soc-btn" title="Facebook" aria-label="Facebook"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 2h-3a5 5 0 00-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 011-1h3z"/></svg></a>
      </div>
    </div>

    <div>
      <h4>Platform</h4>
      <ul class="f-links">
        <?php foreach ($footerPlatformLinks as $link): ?>
        <li><a href="<?= htmlspecialchars($link['url']) ?>"><?= htmlspecialchars($link['label']) ?></a></li>
        <?php endforeach; ?>
      </ul>
    </div>

    <div>
      <h4>Verticals</h4>
      <ul class="f-links">
        <?php foreach ($footerVerticalsLinks as $link): ?>
        <li><a href="<?= htmlspecialchars($link['url']) ?>"><?= htmlspecialchars($link['label']) ?></a></li>
        <?php endforeach; ?>
      </ul>
    </div>

    <div>
      <h4>Contact</h4>
      <ul class="f-links">
        <li><a href="mailto:<?= htmlspecialchars($footerEmail) ?>"><?= htmlspecialchars($footerEmail) ?></a></li>
        <li><a href="https://t.me/<?= htmlspecialchars(ltrim($footerTelegram, '@')) ?>" target="_blank" rel="noopener noreferrer">Telegram: <?= htmlspecialchars($footerTelegram) ?></a></li>
        <?php if ($footerLocation): ?><li><span style="font-size:14px;color:var(--muted)"><?= htmlspecialchars($footerLocation) ?></span></li><?php endif; ?>
        <?php if ($landingPrivacy): ?><li><a href="/privacy-policy">Privacy Policy</a></li><?php endif; ?>
        <li><a href="/terms-of-service">Terms of Service</a></li>
        <li><a href="/affiliate-agreement">Affiliate Agreement</a></li>
        <li><a href="/anti-fraud-policy">Anti-Fraud Policy</a></li>
      </ul>
    </div>
  </div>

  <div class="footer-bottom">
    <div class="legal-row">
      <?php if ($footerPoweredBy): ?><span class="copy-line"><?= htmlspecialchars($footerPoweredBy) ?></span><?php endif; ?>
      <a href="/terms-of-service">Terms of Service</a>
      <?php if ($landingPrivacy): ?><a href="/privacy-policy">Privacy Policy</a><?php endif; ?>
      <a href="/affiliate-agreement">Affiliate Agreement</a>
      <a href="/anti-fraud-policy">Anti-Fraud Policy</a>
      <a href="/gdpr-compliance-policy">GDPR Compliance</a>
      <a href="/refund-payment-policy">Refund Policy</a>
      <a href="/cookie-policy">Cookie Policy</a>
      <a href="/dashboard-disclaimers">Dashboard Disclaimers</a>
    </div>
    <p class="copy-line">&copy; <?= date('Y') ?> <?= htmlspecialchars($siteName) ?>. <?= htmlspecialchars($footerCopyright) ?></p>
  </div>
</footer>

<script>
(function () {
  var header = document.getElementById('siteHeader');
  var toggle = document.getElementById('mobileToggle');

  window.addEventListener('scroll', function () {
    if (window.scrollY > 12) header.classList.add('scrolled');
    else header.classList.remove('scrolled');
  }, { passive: true });

  if (toggle) {
    toggle.addEventListener('click', function () {
      var open = header.classList.toggle('open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.querySelectorAll('#navMenu a').forEach(function (a) {
      a.addEventListener('click', function () {
        header.classList.remove('open');
        toggle.setAttribute('aria-expanded', 'false');
      });
    });
  }

  // Interactive Role Tabs (Affiliates / Advertisers)
  var tabs = document.querySelectorAll('.role-tab');
  tabs.forEach(function (tab) {
    tab.addEventListener('click', function () {
      tabs.forEach(function (t) {
        var selected = t === tab;
        t.setAttribute('aria-selected', selected ? 'true' : 'false');
        var panel = document.getElementById(t.getAttribute('aria-controls'));
        if (panel) panel.hidden = !selected;
      });
    });
  });

  var allowMotion = window.matchMedia('(prefers-reduced-motion: no-preference)').matches;
  var finePointer = window.matchMedia('(pointer: fine)').matches;

  // Subtle 3D Command Deck Tilt
  var deckStage = document.getElementById('deckStage');
  var deckCard = document.getElementById('deckCard');
  if (allowMotion && finePointer && deckStage && deckCard) {
    deckStage.addEventListener('mousemove', function (e) {
      var r = deckStage.getBoundingClientRect();
      var x = (e.clientX - r.left) / r.width;
      var y = (e.clientY - r.top) / r.height;
      deckCard.style.setProperty('--rx', ((0.5 - y) * 8 + 4).toFixed(2) + 'deg');
      deckCard.style.setProperty('--ry', ((x - 0.5) * 10).toFixed(2) + 'deg');
    });
    deckStage.addEventListener('mouseleave', function () {
      deckCard.style.setProperty('--rx', '7deg');
      deckCard.style.setProperty('--ry', '0deg');
    });
  }

  // Subtle 3D Tilt for Bento Cards
  if (allowMotion && finePointer) {
    document.querySelectorAll('.tilt-bento').forEach(function (card) {
      card.addEventListener('mousemove', function (e) {
        var r = card.getBoundingClientRect();
        var x = (e.clientX - r.left) / r.width;
        var y = (e.clientY - r.top) / r.height;
        card.style.setProperty('--rx', ((0.5 - y) * 6).toFixed(2) + 'deg');
        card.style.setProperty('--ry', ((x - 0.5) * 6).toFixed(2) + 'deg');
      });
      card.addEventListener('mouseleave', function () {
        card.style.setProperty('--rx', '0deg');
        card.style.setProperty('--ry', '0deg');
      });
    });
  }

  // Progressive Scroll Reveal Fallback
  if (allowMotion && !(window.CSS && CSS.supports('(animation-timeline: view()) and (animation-range: entry)'))) {
    var nodes = document.querySelectorAll('.reveal');
    if ('IntersectionObserver' in window) {
      var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
          if (en.isIntersecting) {
            en.target.classList.add('in');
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
