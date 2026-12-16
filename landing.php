<?php
if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/core/functions.php';
    $siteName        = setting('site_name', 'MAILSZO');
    $siteUrl         = defined('SITE_URL') ? SITE_URL : '';
    $logoPath        = setting('logo_path', '');
    $loginLogoPath   = setting('login_logo_path', '');
    $faviconPath     = setting('favicon_path', '/assets/img/favicon.png?v=20261206');
    $footerDesc      = setting('footer_desc', 'A global affiliate marketing network connecting advertisers and publishers for mutual growth.');
    $footerCopyright = setting('footer_copyright', 'All rights reserved.');
    $footerSocialTg  = setting('footer_social_telegram', '') ?: 'https://t.me/contotis';
    if ($footerSocialTg === '#') $footerSocialTg = 'https://t.me/contotis';
    $footerSocialLi  = setting('footer_social_linkedin', '#');
    $footerSocialTw  = setting('footer_social_twitter', '#');
    $footerSocialFb  = setting('footer_social_facebook', '#');
    $siteSlug        = strtolower(str_replace(' ', '', $siteName));
    $footerEmail     = setting('footer_contact_email') ?: 'support@' . (strpos($siteSlug, '.') !== false ? $siteSlug : $siteSlug . '.com');
    $footerTelegram  = setting('footer_contact_telegram') ?: '@contotis';
    $footerLocation  = setting('footer_contact_location', 'London, England');
} else {
    $siteName = 'MAILSZO'; $siteUrl = ''; $logoPath = ''; $loginLogoPath = '';
    $faviconPath = '';
    $footerDesc = 'A global affiliate marketing network connecting advertisers and publishers for mutual growth.';
    $footerCopyright = 'All rights reserved.';
    $footerSocialTg = 'https://t.me/contotis'; $footerSocialLi = '#'; $footerSocialTw = '#'; $footerSocialFb = '#';
    $footerEmail = 'support@mailszo.com'; $footerTelegram = '@contotis'; $footerLocation = 'London, England';
}
$navLogo = $loginLogoPath ?: $logoPath;
$displayBrand = strtoupper(preg_replace('/\.com$/i', '', $siteName));

$featuredOffers = [
    [
        'name' => 'Shopify',
        'cat' => 'E-commerce',
        'catBg' => '#ecfdf5',
        'catColor' => '#047857',
        'geo' => 'Global',
        'payout' => '$150',
        'iconBg' => '#eefbe8',
        'iconColor' => '#5e8e3e',
        'iconKey' => 'shopify',
        'type' => 'CPA Merchant Signup',
        'cr' => '6.8%',
        'desc' => 'Promote the world\'s leading commerce platform and earn $150 for every qualified full-price merchant referral globally.'
    ],
    [
        'name' => 'NordVPN',
        'cat' => 'Software',
        'catBg' => '#eff6ff',
        'catColor' => '#1d4ed8',
        'geo' => 'Global',
        'payout' => '$100',
        'iconBg' => '#eef2ff',
        'iconColor' => '#3b5bdb',
        'iconKey' => 'nordvpn',
        'type' => 'CPA Subscription',
        'cr' => '8.2%',
        'desc' => 'Top-converting global cybersecurity VPN with high brand recognition, multi-device apps, and recurring conversion bonuses.'
    ],
    [
        'name' => 'Temu',
        'cat' => 'E-commerce',
        'catBg' => '#ecfdf5',
        'catColor' => '#047857',
        'geo' => 'US, CA, UK + 5',
        'payout' => '$45',
        'iconBg' => '#fff7ed',
        'iconColor' => '#ea580c',
        'iconKey' => 'temu',
        'type' => 'CPA App & Order',
        'cr' => '11.4%',
        'desc' => 'Fast-growing global shopping marketplace with strong mobile app install conversion rates across Tier-1 GEOs.'
    ],
    [
        'name' => 'Bluehost',
        'cat' => 'Web Hosting',
        'catBg' => '#f5f3ff',
        'catColor' => '#6d28d9',
        'geo' => 'Global',
        'payout' => '$65',
        'iconBg' => '#eff6ff',
        'iconColor' => '#2563eb',
        'iconKey' => 'bluehost',
        'type' => 'CPA Qualified Sale',
        'cr' => '5.9%',
        'desc' => 'Trusted web hosting provider recommended by WordPress with high checkout conversion and dedicated affiliate creatives.'
    ],
    [
        'name' => 'Coinbase',
        'cat' => 'Finance',
        'catBg' => '#eff6ff',
        'catColor' => '#1d4ed8',
        'geo' => 'US, CA, EU',
        'payout' => '$120',
        'iconBg' => '#e0ecff',
        'iconColor' => '#0052ff',
        'iconKey' => 'coinbase',
        'type' => 'CPA Funded Account',
        'cr' => '4.9%',
        'desc' => 'Leading regulated digital asset exchange offering top payouts for verified Tier-1 trader registrations.'
    ],
    [
        'name' => 'Fiverr',
        'cat' => 'Freelance',
        'catBg' => '#ecfdf5',
        'catColor' => '#047857',
        'geo' => 'Global',
        'payout' => '$50',
        'iconBg' => '#dcfce7',
        'iconColor' => '#15803d',
        'iconKey' => 'fiverr',
        'type' => 'CPA First-Time Buyer',
        'cr' => '7.5%',
        'desc' => 'Global digital services marketplace converting across content, search, YouTube, and SaaS review traffic.'
    ],
];

function renderOfferSvg(string $key): string {
    switch ($key) {
        case 'shopify':
            return '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>';
        case 'nordvpn':
            return '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="M8 14l2.5-4 2 2.5L14.5 9 17 14"/></svg>';
        case 'temu':
            return '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>';
        case 'bluehost':
            return '<svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor"><rect x="3" y="3" width="4.5" height="4.5" rx="1"/><rect x="9.75" y="3" width="4.5" height="4.5" rx="1"/><rect x="16.5" y="3" width="4.5" height="4.5" rx="1"/><rect x="3" y="9.75" width="4.5" height="4.5" rx="1"/><rect x="9.75" y="9.75" width="4.5" height="4.5" rx="1"/><rect x="16.5" y="9.75" width="4.5" height="4.5" rx="1"/><rect x="3" y="16.5" width="4.5" height="4.5" rx="1"/><rect x="9.75" y="16.5" width="4.5" height="4.5" rx="1"/><rect x="16.5" y="16.5" width="4.5" height="4.5" rx="1"/></svg>';
        case 'coinbase':
            return '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"><path d="M16.5 7.5A7 7 0 1 0 16.5 16.5"/></svg>';
        default:
            return '<span style="font-weight:800;font-size:17px;letter-spacing:-0.04em">fi<span style="color:#10b981">.</span></span>';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<?php if (class_exists('SeoManager')) SeoManager::renderHead($displayBrand . ' – Global Affiliate Marketing Network', $footerDesc ?? '', '/'); else { ?>
<title><?= htmlspecialchars($displayBrand) ?> – Global Affiliate Marketing Network</title>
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
  --blue:#2563eb;
  --blue-dark:#1d4ed8;
  --violet:#6366f1;
  --emerald:#10b981;
  --emerald-dark:#059669;
  --text:#0f172a;
  --text-2:#334155;
  --muted:#64748b;
  --border:rgba(15,23,42,0.08);
  --shadow-sm:0 6px 20px -6px rgba(15,23,42,0.08), 0 1px 2px rgba(15,23,42,0.04);
  --shadow-md:0 18px 42px -14px rgba(37,99,235,0.16), 0 4px 12px -4px rgba(15,23,42,0.06);
  --shadow-lg:0 30px 64px -18px rgba(11,19,43,0.24);
}

html{scroll-behavior:smooth;color-scheme:light;overflow-x:clip}
body{
  font-family:'Inter','Plus Jakarta Sans',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;
  color:var(--text);
  background:
    radial-gradient(ellipse 60% 38% at 6% 4%, rgba(191,219,254,0.48) 0%, transparent 65%),
    radial-gradient(ellipse 55% 38% at 94% 10%, rgba(199,210,254,0.44) 0%, transparent 65%),
    radial-gradient(ellipse 62% 42% at 50% 60%, rgba(224,242,254,0.36) 0%, transparent 70%),
    #f8faff;
  line-height:1.6;
  overflow-x:clip;
  -webkit-font-smoothing:antialiased;
}
h1,h2,h3,h4,.brand-word{font-family:'Plus Jakarta Sans','Inter',-apple-system,sans-serif}
a{text-decoration:none;color:inherit}
button{font-family:inherit}
img,svg{display:block;max-width:100%}

.container{width:100%;max-width:1240px;margin:0 auto;padding:0 18px}

/* ── STICKY NAVIGATION ── */
.navbar{
  position:sticky;top:0;z-index:1000;
  background:rgba(255,255,255,0.90);
  backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);
  border-bottom:1px solid rgba(15,23,42,0.07);
  transition:box-shadow .25s ease, background-color .25s ease;
}
.navbar.scrolled{background:rgba(255,255,255,0.98);box-shadow:0 10px 28px -12px rgba(15,23,42,0.14)}
.nav-inner{height:72px;display:flex;align-items:center;justify-content:space-between;gap:16px}
.brand{display:inline-flex;align-items:center;gap:10px;flex-shrink:0}
.brand-word{font-size:20px;font-weight:800;letter-spacing:-0.025em;color:var(--navy)}
.nav-links{display:none;align-items:center;gap:4px;list-style:none}
.nav-links a{
  font-size:14px;font-weight:500;color:var(--text-2);
  padding:8px 13px;border-radius:9px;transition:color .2s, background-color .2s;
}
.nav-links a:hover{color:var(--blue);background:rgba(37,99,235,0.08)}
.nav-actions{display:none;align-items:center;gap:12px;flex-shrink:0}

.btn{
  display:inline-flex;align-items:center;justify-content:center;gap:7px;
  padding:10px 20px;border-radius:10px;font-size:14px;font-weight:600;
  border:1px solid transparent;cursor:pointer;white-space:nowrap;
  transition:transform .2s cubic-bezier(.22,1,.36,1), box-shadow .2s ease, background-color .2s ease, border-color .2s ease, color .2s ease;
}
.btn-blue{
  background:linear-gradient(135deg,#2563eb 0%,#4f46e5 100%);
  color:#fff;
  box-shadow:0 8px 20px -6px rgba(37,99,235,0.52), inset 0 1px 0 rgba(255,255,255,0.28);
}
.btn-blue:hover{transform:translateY(-2px);box-shadow:0 14px 28px -6px rgba(37,99,235,0.58)}
.btn-white-outline{
  background:#fff;color:var(--navy);border-color:rgba(15,23,42,0.14);
  box-shadow:0 2px 6px rgba(15,23,42,0.05);
}
.btn-white-outline:hover{transform:translateY(-2px);border-color:var(--blue);color:var(--blue)}
.btn-login{color:var(--text-2);font-size:14px;font-weight:600;padding:8px 12px;border-radius:8px;transition:color .2s, background-color .2s}
.btn-login:hover{color:var(--blue);background:rgba(37,99,235,0.06)}
.btn-lg{padding:13px 24px;font-size:14.5px;border-radius:11px}

.menu-btn{
  display:inline-flex;flex-direction:column;justify-content:center;gap:5px;
  background:#fff;border:1px solid rgba(15,23,42,0.14);border-radius:10px;
  width:42px;height:42px;align-items:center;cursor:pointer;
}
.menu-btn span{width:20px;height:2px;background:var(--navy);border-radius:2px;transition:transform .2s, opacity .2s}
.navbar.open .menu-btn span:nth-child(1){transform:translateY(7px) rotate(45deg)}
.navbar.open .menu-btn span:nth-child(2){opacity:0}
.navbar.open .menu-btn span:nth-child(3){transform:translateY(-7px) rotate(-45deg)}

.mobile-drawer{
  display:none;flex-direction:column;gap:4px;
  padding:14px 18px 20px;background:#fff;border-top:1px solid var(--border);
  box-shadow:0 18px 36px -12px rgba(15,23,42,0.16);
}
.navbar.open .mobile-drawer{display:flex}
.mobile-drawer a{padding:10px 12px;border-radius:9px;font-size:15px;font-weight:500;color:var(--text-2)}
.mobile-drawer a:hover{background:rgba(37,99,235,0.08);color:var(--blue)}

/* ── HERO SECTION (FIXED TOP PADDING — ZERO CLIPPING) ── */
.hero{padding:40px 0 36px;position:relative}
.hero-grid{display:grid;grid-template-columns:1fr;gap:36px;align-items:center}
.hero-badge{
  display:inline-flex;align-items:center;gap:8px;flex-wrap:wrap;
  background:rgba(255,255,255,0.92);border:1px solid rgba(37,99,235,0.18);
  border-radius:999px;padding:5px 14px 5px 6px;
  font-size:12.5px;color:var(--muted);font-weight:500;
  box-shadow:0 6px 16px -6px rgba(37,99,235,0.15);
  margin-bottom:22px;
}
.hero-badge-pill{
  background:linear-gradient(135deg,#eff6ff,#e0e7ff);color:var(--blue);
  font-weight:700;padding:3px 11px;border-radius:999px;font-size:12px;
}
.hero h1{
  font-size:clamp(36px,5.2vw,58px);font-weight:800;line-height:1.06;
  letter-spacing:-0.03em;color:var(--navy);margin-bottom:18px;
}
.hero h1 .blue-line{
  background:linear-gradient(135deg,#2563eb 0%,#4f46e5 100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
}
.hero-sub{
  font-size:16px;color:var(--muted);line-height:1.7;
  max-width:510px;margin-bottom:28px;
}
.hero-btns{display:flex;flex-wrap:wrap;gap:12px;margin-bottom:32px}

/* Fixed Crisp & Responsive Hero Stats */
.hero-stats{
  display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;max-width:580px;
}
.h-stat{
  display:flex;align-items:center;gap:11px;
  background:rgba(255,255,255,0.86);
  border:1px solid rgba(15,23,42,0.07);
  border-radius:14px;padding:10px 12px;
  box-shadow:0 6px 18px -10px rgba(15,23,42,0.10);
  min-width:0;
}
.h-stat-ico{
  width:40px;height:40px;border-radius:11px;
  background:linear-gradient(135deg,#eff6ff 0%,#dbeafe 100%);
  border:1px solid rgba(37,99,235,0.18);
  color:#2563eb;
  display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;
  box-shadow:0 4px 10px -4px rgba(37,99,235,0.22);
}
.h-stat-ico svg{width:19px;height:19px;display:block;flex-shrink:0}
.h-stat > div{min-width:0}
.h-stat strong{
  display:block;font-family:'Plus Jakarta Sans',sans-serif;
  font-size:17px;font-weight:800;color:var(--navy);line-height:1.15;
}
.h-stat > div > span{
  display:block;font-size:11.5px;color:var(--muted);font-weight:500;margin-top:2px;
  line-height:1.25;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;
}

/* Hero Right Visual Stage (Seamless Feathered Blending + No Clipping) */
.hero-stage{
  position:relative;display:flex;flex-direction:column;align-items:center;
  padding-top:12px;
}
.hero-art-box{
  position:relative;width:100%;max-width:520px;min-height:340px;
  display:flex;align-items:flex-end;justify-content:center;
}
.hero-photo-wrap{
  position:relative;z-index:2;width:min(380px, 86%);margin:0 auto;
}
.hero-photo{
  width:100%;height:auto;
  mix-blend-mode:multiply;
  mask-image:radial-gradient(ellipse 76% 84% at 50% 44%, #000 58%, transparent 98%);
  -webkit-mask-image:radial-gradient(ellipse 76% 84% at 50% 44%, #000 58%, transparent 98%);
}
.hero-globe-mini{
  position:absolute;right:0;bottom:24px;width:175px;z-index:1;
  mix-blend-mode:multiply;pointer-events:none;
  mask-image:radial-gradient(circle at center, #000 62%, transparent 96%);
  -webkit-mask-image:radial-gradient(circle at center, #000 62%, transparent 96%);
}

/* Desktop Floating Cards — Positioned Cleanly Inside Frame */
.h-float{
  position:absolute;z-index:4;
  background:rgba(255,255,255,0.95);
  backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);
  border:1px solid rgba(255,255,255,1);
  border-radius:14px;padding:12px 14px;
  box-shadow:0 16px 36px -10px rgba(15,23,42,0.16), 0 2px 8px rgba(37,99,235,0.08);
  display:none;
  transition:transform .25s ease;
}
.hf-rev{top:18px;left:0;width:176px}
.hf-conv{top:14px;right:0;width:164px}
.hf-higher{top:172px;left:-14px;align-items:center;gap:10px;padding:10px 13px}
.hf-clicks{top:136px;right:-8px;width:158px}
.hf-geo{bottom:10px;right:8px;padding:10px 14px}
.hf-lbl{font-size:10.5px;font-weight:600;color:var(--muted)}
.hf-val{font-family:'Plus Jakarta Sans',sans-serif;font-size:18px;font-weight:800;color:var(--navy);line-height:1.15;margin-top:2px}
.hf-up{font-size:11px;font-weight:700;color:var(--emerald-dark)}
.mini-bars{display:flex;align-items:flex-end;gap:4px;height:28px;margin-top:8px}
.mini-bars span{flex:1;border-radius:3px 3px 0 0;background:linear-gradient(180deg,#60a5fa,#2563eb)}
.avatar-cluster{display:flex;align-items:center;margin-top:6px}
.avatar-cluster i{
  width:26px;height:26px;border-radius:50%;border:2px solid #fff;margin-left:-7px;
  font-style:normal;font-size:10px;font-weight:700;color:#fff;
  display:inline-flex;align-items:center;justify-content:center;
}
.avatar-cluster i:first-child{margin-left:0}

/* Mobile/Tablet Compact Metrics Strip Below Hero Photo */
.hero-mobile-cards{
  display:grid;grid-template-columns:repeat(2,1fr);gap:10px;
  width:100%;max-width:460px;margin-top:14px;
}
.hm-card{
  background:rgba(255,255,255,0.94);border:1px solid var(--border);
  border-radius:12px;padding:12px 14px;box-shadow:var(--shadow-sm);
}

/* ── 4 FEATURE STRIP CARDS ── */
.strip-section{padding:16px 0 56px}
.strip-grid{display:grid;grid-template-columns:1fr;gap:14px}
.strip-card{
  background:#fff;border:1px solid var(--border);
  border-radius:16px;padding:20px;
  display:flex;align-items:flex-start;gap:14px;
  box-shadow:var(--shadow-sm);
  transition:transform .22s ease, box-shadow .22s ease, border-color .22s ease;
}
.strip-card:hover{transform:translateY(-4px);border-color:rgba(37,99,235,0.28);box-shadow:var(--shadow-md)}
.strip-ico{
  width:46px;height:46px;border-radius:12px;
  background:linear-gradient(135deg,#eff6ff 0%,#e0e7ff 100%);
  border:1px solid rgba(37,99,235,0.16);
  color:var(--blue);
  display:flex;align-items:center;justify-content:center;flex-shrink:0;
}
.strip-card h3{font-size:15px;font-weight:700;color:var(--navy);margin-bottom:4px}
.strip-card p{font-size:13px;color:var(--muted);line-height:1.55}

/* ── FEATURED OFFERS MARKETPLACE ── */
.section{padding:56px 0}
.sec-top{
  display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:16px;margin-bottom:22px;
}
.kicker{
  display:inline-flex;align-items:center;gap:6px;
  font-size:11.5px;font-weight:700;text-transform:uppercase;
  letter-spacing:.08em;color:var(--blue);margin-bottom:6px;
}
.sec-title{
  font-size:clamp(24px,3.2vw,34px);font-weight:800;letter-spacing:-0.025em;color:var(--navy);line-height:1.15;
}
.sec-sub{font-size:15px;color:var(--muted);margin-top:6px;max-width:560px}
.view-all{font-size:14px;font-weight:700;color:var(--blue);display:inline-flex;align-items:center;gap:5px}
.view-all:hover{text-decoration:underline}

.cat-pills{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:24px}
.cat-pill{
  background:#fff;border:1px solid rgba(15,23,42,0.12);color:var(--text-2);
  border-radius:999px;padding:7px 14px;font-size:12.5px;font-weight:600;cursor:pointer;
  transition:background-color .2s, color .2s, border-color .2s;
}
.cat-pill:hover{border-color:var(--blue);color:var(--blue)}
.cat-pill.active{background:var(--navy);color:#fff;border-color:var(--navy)}

.offers-6{display:grid;grid-template-columns:1fr;gap:14px}
.offer-card{
  background:#fff;border:1px solid var(--border);border-radius:16px;padding:18px;
  box-shadow:var(--shadow-sm);display:flex;flex-direction:column;justify-content:space-between;gap:14px;
  transition:transform .22s ease, box-shadow .22s ease, border-color .22s ease;
}
.offer-card:hover{transform:translateY(-4px);border-color:rgba(37,99,235,0.3);box-shadow:var(--shadow-md)}
.offer-card[hidden]{display:none}
.oc-head{display:flex;align-items:center;justify-content:space-between;gap:8px}
.oc-logo{
  width:44px;height:44px;border-radius:11px;
  display:flex;align-items:center;justify-content:center;flex-shrink:0;
}
.oc-cat{font-size:10.5px;font-weight:700;padding:3px 9px;border-radius:999px;white-space:nowrap}
.oc-name{font-size:16px;font-weight:700;color:var(--navy);margin-top:12px}
.oc-geo{font-size:12px;color:var(--muted);margin-top:3px;display:flex;align-items:center;gap:5px}
.oc-pay{margin-top:12px}
.oc-pay strong{font-family:'Plus Jakarta Sans',sans-serif;font-size:21px;font-weight:800;color:var(--navy);display:block;line-height:1.1}
.oc-pay span{font-size:11px;color:var(--muted);font-weight:600}
.oc-btn{
  width:100%;padding:9px 12px;border-radius:10px;
  background:#f8fafc;border:1px solid rgba(15,23,42,0.10);
  color:var(--blue);font-size:12.5px;font-weight:700;cursor:pointer;
  transition:background-color .2s, color .2s, border-color .2s;
}
.oc-btn:hover{background:var(--blue);color:#fff;border-color:var(--blue)}

dialog.offer-dlg{
  margin:auto;width:min(460px, calc(100% - 28px));
  border:1px solid var(--border);border-radius:18px;padding:26px;
  box-shadow:var(--shadow-lg);background:#fff;
}
dialog.offer-dlg::backdrop{background:rgba(11,19,43,0.52);backdrop-filter:blur(4px)}

/* ── DASHBOARD SHOWCASE (INTERACTIVE DARK DESKTOP + LIGHT MOBILE) ── */
.dash-section{padding:64px 0}
.dash-layout{display:grid;grid-template-columns:1fr;gap:36px;align-items:center}
.check-list{list-style:none;display:flex;flex-direction:column;gap:11px;margin:20px 0 26px}
.check-list li{display:flex;align-items:center;gap:10px;font-size:14.5px;font-weight:500;color:var(--text-2)}
.check-dot{
  width:22px;height:22px;border-radius:50%;background:linear-gradient(135deg,#2563eb,#4f46e5);color:#fff;
  display:inline-flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;flex-shrink:0;
}

.dash-stage{position:relative;padding-bottom:10px}
.dark-dash{
  background:linear-gradient(160deg,#0b132b 0%,#14213d 100%);
  color:#f8fafc;border-radius:20px;
  border:1px solid rgba(255,255,255,0.10);
  box-shadow:var(--shadow-lg);
  overflow:hidden;
  display:grid;grid-template-columns:1fr;
}
.dd-side{
  display:none;background:rgba(6,10,22,0.55);padding:20px 14px;
  border-right:1px solid rgba(255,255,255,0.08);flex-direction:column;gap:6px;
}
.dd-side-brand{display:flex;align-items:center;gap:8px;font-family:'Plus Jakarta Sans',sans-serif;font-weight:800;font-size:14px;margin-bottom:16px;padding-left:6px}
.dd-nav-i{padding:8px 11px;border-radius:8px;font-size:12px;color:#94a3b8;font-weight:500;display:flex;align-items:center;gap:8px}
.dd-nav-i.active{background:var(--blue);color:#fff;font-weight:600}
.dd-main{padding:20px}
.dd-head{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:16px;flex-wrap:wrap}
.dd-head h3{font-size:15px;font-weight:700;color:#fff}
.dd-head p{font-size:11.5px;color:#94a3b8}
.dd-range{display:inline-flex;background:rgba(255,255,255,0.08);border-radius:8px;padding:3px;gap:2px}
.dd-rbtn{
  border:none;background:transparent;color:#cbd5e1;font-size:11px;font-weight:700;
  padding:5px 10px;border-radius:6px;cursor:pointer;transition:background-color .2s, color .2s;
}
.dd-rbtn.active{background:var(--blue);color:#fff}
.dd-kpis{display:grid;grid-template-columns:repeat(2,1fr);gap:10px;margin-bottom:16px}
.dd-kpi{background:rgba(255,255,255,0.05);border:1px solid rgba(255,255,255,0.08);border-radius:11px;padding:11px 12px}
.dd-kpi-l{font-size:10.5px;color:#94a3b8}
.dd-kpi-v{font-family:'Plus Jakarta Sans',sans-serif;font-size:17px;font-weight:800;color:#fff;margin:2px 0}
.dd-kpi-d{font-size:10.5px;font-weight:700;color:#34d399}
.dd-bottom{display:grid;grid-template-columns:1fr;gap:12px}
.dd-panel{background:rgba(255,255,255,0.04);border:1px solid rgba(255,255,255,0.08);border-radius:12px;padding:14px}
.dd-panel-t{font-size:12px;font-weight:700;color:#e2e8f0;margin-bottom:10px}
.geo-row{display:flex;justify-content:space-between;align-items:center;font-size:11.5px;color:#cbd5e1;padding:5px 0;border-bottom:1px solid rgba(255,255,255,0.06)}
.geo-row:last-child{border-bottom:none}

/* Overlapping Light Mobile Phone Mockup */
.phone-mock{
  display:none;
  position:absolute;right:0;bottom:-14px;width:202px;
  background:#fff;border:6px solid #0f172a;border-radius:26px;
  padding:14px 12px;box-shadow:0 26px 54px -12px rgba(11,19,43,0.40);
  z-index:5;color:var(--navy);
}
.phone-notch{width:54px;height:5px;border-radius:99px;background:#e2e8f0;margin:0 auto 10px}
.pm-lbl{font-size:10px;color:var(--muted);font-weight:600}
.pm-val{font-family:'Plus Jakarta Sans',sans-serif;font-size:18px;font-weight:800;color:var(--navy)}
.pm-row{display:flex;justify-content:space-between;font-size:10.5px;padding:6px 0;border-bottom:1px solid var(--border);color:var(--text-2)}
.pm-row strong{color:var(--navy)}
.pm-btn{
  display:block;width:100%;margin-top:10px;text-align:center;
  background:linear-gradient(135deg,#2563eb,#4f46e5);color:#fff;
  font-size:11px;font-weight:700;padding:8px;border-radius:8px;
}

/* ── FOR ADVERTISERS SECTION ── */
.adv-section{padding:64px 0 56px}
.adv-grid{display:grid;grid-template-columns:1fr;gap:30px;align-items:center}
.adv-globe-box{position:relative;display:flex;justify-content:center;align-items:center;min-height:240px}
.adv-globe-img{
  width:min(270px, 82%);mix-blend-mode:multiply;
  mask-image:radial-gradient(circle at center, #000 62%, transparent 96%);
  -webkit-mask-image:radial-gradient(circle at center, #000 62%, transparent 96%);
}
.globe-pill{
  position:absolute;right:6px;bottom:14px;
  background:rgba(255,255,255,0.96);border:1px solid var(--border);
  border-radius:14px;padding:12px 14px;box-shadow:var(--shadow-md);
}
.globe-pill strong{display:block;font-size:13px;color:var(--navy)}
.globe-pill span{display:block;font-size:11px;color:var(--muted)}
.adv-features-2x2{display:grid;grid-template-columns:1fr;gap:12px}
.af-card{
  background:#fff;border:1px solid var(--border);border-radius:14px;padding:16px;
  display:flex;align-items:flex-start;gap:12px;box-shadow:var(--shadow-sm);
  transition:transform .2s ease, box-shadow .2s ease, border-color .2s ease;
}
.af-card:hover{transform:translateY(-3px);border-color:rgba(37,99,235,0.28);box-shadow:var(--shadow-md)}
.af-ico{
  width:40px;height:40px;border-radius:10px;
  background:linear-gradient(135deg,#eff6ff,#e0e7ff);border:1px solid rgba(37,99,235,0.16);
  color:var(--blue);display:flex;align-items:center;justify-content:center;flex-shrink:0;
}
.af-card h4{font-size:14.5px;font-weight:700;color:var(--navy);margin-bottom:3px}
.af-card p{font-size:12.5px;color:var(--muted);line-height:1.45}

/* ── GRADIENT CTA BANNER ── */
.cta-wrap{padding:16px 0 60px}
.cta-banner{
  background:linear-gradient(125deg,#1d4ed8 0%,#2563eb 48%,#6366f1 100%);
  border-radius:22px;padding:38px 26px;color:#fff;
  display:flex;flex-direction:column;gap:22px;align-items:flex-start;justify-content:space-between;
  box-shadow:0 24px 52px -14px rgba(37,99,235,0.45);
  position:relative;overflow:hidden;
}
.cta-banner::after{
  content:'';position:absolute;right:-60px;top:-60px;width:260px;height:260px;border-radius:50%;
  background:radial-gradient(circle, rgba(255,255,255,0.22) 0%, transparent 70%);pointer-events:none;
}
.cta-kicker{font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:#bfdbfe;margin-bottom:6px;display:block}
.cta-banner h2{font-size:clamp(24px,3.2vw,34px);font-weight:800;letter-spacing:-0.02em;margin-bottom:6px}
.cta-banner p{font-size:14.5px;color:#dbeafe;max-width:520px}
.cta-btns{display:flex;flex-wrap:wrap;gap:12px;position:relative;z-index:1}
.btn-cta-white{background:#fff;color:var(--blue-dark);box-shadow:0 8px 20px -6px rgba(0,0,0,0.25)}
.btn-cta-white:hover{transform:translateY(-2px)}
.btn-cta-ghost{background:rgba(255,255,255,0.14);color:#fff;border:1px solid rgba(255,255,255,0.38)}
.btn-cta-ghost:hover{background:rgba(255,255,255,0.22);transform:translateY(-2px)}

/* ── DEEP NAVY FOOTER ── */
footer{background:var(--navy);color:#cbd5e1;padding:58px 0 32px}
.footer-grid{display:grid;grid-template-columns:1fr;gap:30px;margin-bottom:36px}
footer .brand-word{color:#fff}
.footer-desc{font-size:13.5px;color:#94a3b8;line-height:1.65;margin:12px 0 18px;max-width:270px}
.soc-row{display:flex;gap:8px}
.soc{
  width:34px;height:34px;border-radius:9px;background:rgba(255,255,255,0.08);
  border:1px solid rgba(255,255,255,0.10);color:#cbd5e1;
  display:inline-flex;align-items:center;justify-content:center;
  transition:background-color .2s, color .2s, transform .2s;
}
.soc:hover{background:var(--blue);border-color:var(--blue);color:#fff;transform:translateY(-2px)}
footer h4{font-size:13px;font-weight:700;color:#fff;margin-bottom:12px}
.f-list{list-style:none;display:flex;flex-direction:column;gap:8px}
.f-list a{font-size:13.5px;color:#94a3b8;transition:color .2s}
.f-list a:hover{color:#fff}
.news-form{display:flex;gap:6px;margin-top:10px}
.news-input{
  flex:1;min-width:0;padding:10px 12px;border-radius:9px;
  background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.15);
  color:#fff;font-size:13px;outline:none;
}
.news-input:focus{border-color:#60a5fa}
.news-input::placeholder{color:#94a3b8}
.news-btn{
  padding:10px 15px;border-radius:9px;border:none;background:var(--blue);color:#fff;
  font-weight:700;cursor:pointer;transition:background-color .2s;
}
.news-btn:hover{background:var(--blue-dark)}
.footer-copy{
  padding-top:20px;border-top:1px solid rgba(255,255,255,0.08);
  font-size:12.5px;color:#64748b;display:flex;justify-content:space-between;flex-wrap:wrap;gap:12px;
}

/* ── RESPONSIVE BREAKPOINTS (MOBILE-FIRST) ── */
@media (min-width:640px){
  .container{padding:0 24px}
  .hero-stats{grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
  .strip-grid{grid-template-columns:repeat(2,1fr)}
  .offers-6{grid-template-columns:repeat(2,1fr)}
  .dd-kpis{grid-template-columns:repeat(4,1fr)}
  .adv-features-2x2{grid-template-columns:repeat(2,1fr)}
  .footer-grid{grid-template-columns:repeat(2,1fr)}
}
@media (min-width:960px){
  .container{padding:0 28px}
  .nav-links,.nav-actions{display:flex}
  .menu-btn,.mobile-drawer{display:none!important}
  .hero{padding:76px 0 42px}
  .hero-grid{grid-template-columns:1fr 1fr;gap:36px}
  .hero-art-box{min-height:440px}
  .h-float{display:block}
  .hf-higher{display:flex}
  .hero-mobile-cards{display:none}
  .strip-grid{grid-template-columns:repeat(4,1fr)}
  .offers-6{grid-template-columns:repeat(3,1fr)}
  .dash-layout{grid-template-columns:0.86fr 1.14fr;gap:42px}
  .dark-dash{grid-template-columns:154px 1fr;margin-right:64px}
  .dd-side{display:flex}
  .dd-bottom{grid-template-columns:1.35fr 0.65fr}
  .phone-mock{display:block}
  .adv-grid{grid-template-columns:0.85fr 1fr 1.15fr;gap:28px}
  .cta-banner{flex-direction:row;align-items:center;padding:42px 46px}
  .footer-grid{grid-template-columns:1.3fr 0.8fr 0.9fr 0.8fr 0.9fr 1.3fr}
}
@media (min-width:1180px){
  .hero-stats{grid-template-columns:repeat(4,minmax(0,1fr));max-width:640px;gap:10px}
  .h-stat{padding:9px 10px;gap:9px}
  .h-stat-ico{width:36px;height:36px}
  .h-stat strong{font-size:15.5px}
  .h-stat > div > span{font-size:11px}
  .offers-6{grid-template-columns:repeat(6,1fr)}
}
</style>
</head>
<body id="home">

<!-- TOP NAVIGATION -->
<header class="navbar" id="navbar">
  <div class="container nav-inner">
    <a href="#home" class="brand">
      <?php if ($navLogo): ?>
        <img src="<?= htmlspecialchars($navLogo) ?>" alt="<?= htmlspecialchars($displayBrand) ?>" style="max-height:36px;width:auto">
      <?php else: ?>
        <svg width="32" height="32" viewBox="0 0 36 36" fill="none" aria-hidden="true">
          <defs>
            <linearGradient id="mzLogoG" x1="0" y1="0" x2="36" y2="36" gradientUnits="userSpaceOnUse">
              <stop offset="0%" stop-color="#2563eb"/>
              <stop offset="100%" stop-color="#6366f1"/>
            </linearGradient>
          </defs>
          <path d="M4 28V9.5C4 7.6 6.2 6.6 7.7 7.8L18 16.5L28.3 7.8C29.8 6.6 32 7.6 32 9.5V28H26.2V16.8L18 23.6L9.8 16.8V28H4Z" fill="url(#mzLogoG)"/>
        </svg>
        <span class="brand-word"><?= htmlspecialchars($displayBrand) ?></span>
      <?php endif; ?>
    </a>

    <nav aria-label="Main navigation">
      <ul class="nav-links">
        <li><a href="#home">Home</a></li>
        <li><a href="#affiliates">Affiliates</a></li>
        <li><a href="#advertisers">Advertisers</a></li>
        <li><a href="#marketplace">Marketplace</a></li>
        <li><a href="#dashboard">About Us</a></li>
        <li><a href="#contact">Resources</a></li>
      </ul>
    </nav>

    <div class="nav-actions">
      <a href="/login" class="btn-login">Login</a>
      <a href="/register" class="btn btn-blue">Join Now &rarr;</a>
    </div>

    <button type="button" class="menu-btn" id="menuBtn" aria-label="Toggle menu" aria-expanded="false">
      <span></span><span></span><span></span>
    </button>
  </div>

  <div class="mobile-drawer" id="mobileDrawer">
    <a href="#home">Home</a>
    <a href="#affiliates">Affiliates</a>
    <a href="#advertisers">Advertisers</a>
    <a href="#marketplace">Marketplace</a>
    <a href="#dashboard">About Us</a>
    <a href="#contact">Resources</a>
    <div style="display:flex;gap:10px;padding-top:12px;margin-top:6px;border-top:1px solid var(--border)">
      <a href="/login" class="btn btn-white-outline" style="flex:1">Login</a>
      <a href="/register" class="btn btn-blue" style="flex:1">Join Now &rarr;</a>
    </div>
  </div>
</header>

<main>
  <!-- HERO SECTION -->
  <section class="hero" id="affiliates">
    <div class="container hero-grid">
      <div>
        <div class="hero-badge">
          <span class="hero-badge-pill">Global Affiliate Marketing Network</span>
          <span>&bull; Trusted by 10,000+ affiliates worldwide</span>
        </div>

        <h1>
          Your Traffic.<br>
          Your Growth.<br>
          <span class="blue-line">Your Earnings.</span>
        </h1>

        <p class="hero-sub">
          Discover premium affiliate offers, connect with global advertisers, and maximize your performance with intelligent tracking technology.
        </p>

        <div class="hero-btns">
          <a href="/register" class="btn btn-blue btn-lg">Join as Affiliate &rarr;</a>
          <a href="/register?role=advertiser" class="btn btn-white-outline btn-lg">Become an Advertiser</a>
        </div>

        <div class="hero-stats">
          <div class="h-stat">
            <span class="h-stat-ico" aria-hidden="true">
              <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            </span>
            <div><strong data-counter="10000" data-suffix="+">10,000+</strong><span>Active Affiliates</span></div>
          </div>
          <div class="h-stat">
            <span class="h-stat-ico" aria-hidden="true">
              <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
            </span>
            <div><strong data-counter="500" data-suffix="+">500+</strong><span>Premium Offers</span></div>
          </div>
          <div class="h-stat">
            <span class="h-stat-ico" aria-hidden="true">
              <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
            </span>
            <div><strong data-counter="200" data-suffix="+">200+</strong><span>Advertisers</span></div>
          </div>
          <div class="h-stat">
            <span class="h-stat-ico" aria-hidden="true">
              <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
            </span>
            <div><strong data-counter="150" data-suffix="+">150+</strong><span>Countries</span></div>
          </div>
        </div>
      </div>

      <!-- Right Hero Visual Composition -->
      <div class="hero-stage" id="heroStage">
        <div class="hero-art-box">
          <img src="/assets/img/globe-3d.jpg" alt="" class="hero-globe-mini" aria-hidden="true">

          <div class="hero-photo-wrap">
            <img src="/assets/img/hero-woman.jpg" alt="Affiliate marketing manager reviewing campaign analytics on laptop" class="hero-photo" fetchpriority="high">
          </div>

          <!-- Floating Card 1: Total Revenue -->
          <div class="h-float hf-rev" data-parallax="12">
            <div class="hf-lbl">Total Revenue</div>
            <div class="hf-val">$124,430</div>
            <div class="hf-up">&#8593; +24%</div>
            <div class="mini-bars" aria-hidden="true">
              <span style="height:38%"></span><span style="height:55%"></span><span style="height:45%"></span>
              <span style="height:70%"></span><span style="height:62%"></span><span style="height:86%"></span><span style="height:100%"></span>
            </div>
          </div>

          <!-- Floating Card 2: Conversions -->
          <div class="h-float hf-conv" data-parallax="-10">
            <div class="hf-lbl">Conversions</div>
            <div class="hf-val">2,842</div>
            <div class="hf-up">&#8593; +19%</div>
            <svg viewBox="0 0 130 26" fill="none" style="width:100%;height:24px;margin-top:4px" aria-hidden="true">
              <path d="M2 20 L28 15 L54 17 L82 8 L106 11 L128 3" stroke="#2563eb" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
          </div>

          <!-- Floating Card 3: Higher Conversions -->
          <div class="h-float hf-higher" data-parallax="8">
            <span style="width:30px;height:30px;border-radius:8px;background:linear-gradient(135deg,#2563eb,#4f46e5);color:#fff;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"><line x1="7" y1="17" x2="17" y2="7"/><polyline points="7 7 17 7 17 17"/></svg>
            </span>
            <div>
              <div style="font-size:12px;font-weight:700;color:var(--navy)">Higher Conversions</div>
              <div style="font-size:10.5px;color:var(--muted)">Bigger Opportunities</div>
            </div>
          </div>

          <!-- Floating Card 4: Clicks -->
          <div class="h-float hf-clicks" data-parallax="-14">
            <div class="hf-lbl">Clicks</div>
            <div class="hf-val">18,421</div>
            <div class="hf-up">&#8593; +32%</div>
            <div class="mini-bars" aria-hidden="true" style="height:22px">
              <span style="height:45%"></span><span style="height:60%"></span><span style="height:52%"></span>
              <span style="height:78%"></span><span style="height:95%"></span>
            </div>
          </div>

          <!-- Floating Card 5: 150+ Countries -->
          <div class="h-float hf-geo" data-parallax="10">
            <div style="font-family:'Plus Jakarta Sans',sans-serif;font-size:14.5px;font-weight:800;color:var(--navy)">150+</div>
            <div style="font-size:10.5px;color:var(--muted)">Countries Worldwide</div>
            <div class="avatar-cluster" aria-hidden="true">
              <i style="background:#2563eb">A</i>
              <i style="background:#10b981">M</i>
              <i style="background:#6366f1">S</i>
            </div>
          </div>
        </div>

        <!-- Clean Responsive Metrics Grid on Mobile/Tablet -->
        <div class="hero-mobile-cards" aria-hidden="true">
          <div class="hm-card"><div class="hf-lbl">Total Revenue</div><div class="hf-val">$124,430</div><div class="hf-up">&#8593; +24%</div></div>
          <div class="hm-card"><div class="hf-lbl">Conversions</div><div class="hf-val">2,842</div><div class="hf-up">&#8593; +19%</div></div>
          <div class="hm-card"><div class="hf-lbl">Clicks</div><div class="hf-val">18,421</div><div class="hf-up">&#8593; +32%</div></div>
          <div class="hm-card"><div class="hf-lbl">Global Reach</div><div class="hf-val">150+ GEOs</div><div class="hf-up">Verified</div></div>
        </div>
      </div>
    </div>
  </section>

  <!-- 4 HORIZONTAL FEATURE STRIP -->
  <section class="strip-section">
    <div class="container strip-grid">
      <div class="strip-card">
        <div class="strip-ico" aria-hidden="true">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 12 20 22 4 22 4 12"/><rect x="2" y="7" width="20" height="5"/><line x1="12" y1="22" x2="12" y2="7"/><path d="M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7z"/><path d="M12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"/></svg>
        </div>
        <div>
          <h3>Premium Affiliate Offers</h3>
          <p>Access exclusive, high-converting offers from top global brands.</p>
        </div>
      </div>

      <div class="strip-card">
        <div class="strip-ico" aria-hidden="true">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
        </div>
        <div>
          <h3>Real-Time Conversion Tracking</h3>
          <p>Track your performance with accurate, real-time analytics.</p>
        </div>
      </div>

      <div class="strip-card">
        <div class="strip-ico" aria-hidden="true">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
        </div>
        <div>
          <h3>Fast &amp; Reliable Payments</h3>
          <p>Get paid on time with multiple payment options worldwide.</p>
        </div>
      </div>

      <div class="strip-card">
        <div class="strip-ico" aria-hidden="true">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>
        </div>
        <div>
          <h3>Advanced Fraud Detection</h3>
          <p>Our AI technology ensures a fair and transparent ecosystem.</p>
        </div>
      </div>
    </div>
  </section>

  <!-- FEATURED OFFERS IN OUR MARKETPLACE -->
  <section class="section" id="marketplace">
    <div class="container">
      <div class="sec-top">
        <div>
          <span class="kicker">Explore Opportunities</span>
          <h2 class="sec-title">Featured Offers in Our Marketplace</h2>
          <p class="sec-sub">High-converting offers from trusted global brands. Find the perfect offers for your audience.</p>
        </div>
        <a href="/register" class="view-all">View All Offers &rarr;</a>
      </div>

      <div class="cat-pills" role="group" aria-label="Filter offers by vertical">
        <button type="button" class="cat-pill active" data-cat="All">All Offers</button>
        <button type="button" class="cat-pill" data-cat="E-commerce">E-commerce</button>
        <button type="button" class="cat-pill" data-cat="Software">Software</button>
        <button type="button" class="cat-pill" data-cat="Web Hosting">Web Hosting</button>
        <button type="button" class="cat-pill" data-cat="Finance">Finance</button>
        <button type="button" class="cat-pill" data-cat="Freelance">Freelance</button>
      </div>

      <div class="offers-6" id="offersGrid">
        <?php foreach ($featuredOffers as $o): ?>
        <article class="offer-card" data-category="<?= htmlspecialchars($o['cat']) ?>">
          <div>
            <div class="oc-head">
              <div class="oc-logo" style="background:<?= $o['iconBg'] ?>;color:<?= $o['iconColor'] ?>" aria-hidden="true"><?= renderOfferSvg($o['iconKey']) ?></div>
              <span class="oc-cat" style="background:<?= $o['catBg'] ?>;color:<?= $o['catColor'] ?>"><?= htmlspecialchars($o['cat']) ?></span>
            </div>
            <h3 class="oc-name"><?= htmlspecialchars($o['name']) ?></h3>
            <div class="oc-geo">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
              <span><?= htmlspecialchars($o['geo']) ?></span>
            </div>
            <div class="oc-pay">
              <strong><?= htmlspecialchars($o['payout']) ?></strong>
              <span>CPA Payout</span>
            </div>
          </div>
          <button
            type="button"
            class="oc-btn offer-detail-btn"
            data-name="<?= htmlspecialchars($o['name']) ?>"
            data-cat="<?= htmlspecialchars($o['cat']) ?>"
            data-geo="<?= htmlspecialchars($o['geo']) ?>"
            data-payout="<?= htmlspecialchars($o['payout']) ?>"
            data-type="<?= htmlspecialchars($o['type']) ?>"
            data-cr="<?= htmlspecialchars($o['cr']) ?>"
            data-desc="<?= htmlspecialchars($o['desc']) ?>"
          >View Offer &rarr;</button>
        </article>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- TRACK, ANALYZE, GROW — INTERACTIVE DARK DESKTOP + LIGHT MOBILE DASHBOARD -->
  <section class="dash-section" id="dashboard">
    <div class="container dash-layout">
      <div>
        <span class="kicker">Track, Analyze, Grow</span>
        <h2 class="sec-title">A Dashboard Built for Your Success</h2>
        <p class="sec-sub" style="margin-top:12px">
          Get real-time insights, track your performance, optimize your campaigns, and maximize your earnings with our powerful analytics platform.
        </p>

        <ul class="check-list">
          <li><span class="check-dot">&#10003;</span>Real-time performance tracking</li>
          <li><span class="check-dot">&#10003;</span>Detailed analytics and reporting</li>
          <li><span class="check-dot">&#10003;</span>Customizable dashboards</li>
          <li><span class="check-dot">&#10003;</span>Track clicks, conversions and revenue</li>
        </ul>

        <a href="/register" class="btn btn-blue btn-lg">Explore Platform &rarr;</a>
      </div>

      <div class="dash-stage">
        <!-- Dark Navy Desktop SaaS Dashboard -->
        <div class="dark-dash">
          <aside class="dd-side" aria-hidden="true">
            <div class="dd-side-brand">
              <span style="color:#60a5fa">M</span> <?= htmlspecialchars($displayBrand) ?>
            </div>
            <div class="dd-nav-i active">Dashboard</div>
            <div class="dd-nav-i">Offers</div>
            <div class="dd-nav-i">Reports</div>
            <div class="dd-nav-i">Payments</div>
            <div class="dd-nav-i">Tools</div>
            <div class="dd-nav-i">Support</div>
          </aside>

          <div class="dd-main">
            <div class="dd-head">
              <div>
                <h3>Good morning, Alex</h3>
                <p>Here's your live performance overview</p>
              </div>
              <div class="dd-range" role="group" aria-label="Dashboard timeframe">
                <button type="button" class="dd-rbtn" data-range="7d">7D</button>
                <button type="button" class="dd-rbtn active" data-range="30d">30D</button>
                <button type="button" class="dd-rbtn" data-range="90d">90D</button>
              </div>
            </div>

            <div class="dd-kpis">
              <div class="dd-kpi">
                <div class="dd-kpi-l">Total Revenue</div>
                <div class="dd-kpi-v" id="ddRev">$12,430</div>
                <div class="dd-kpi-d" id="ddRevD">&#8593; +24%</div>
              </div>
              <div class="dd-kpi">
                <div class="dd-kpi-l">Clicks</div>
                <div class="dd-kpi-v" id="ddClicks">48,921</div>
                <div class="dd-kpi-d" id="ddClicksD">&#8593; +32%</div>
              </div>
              <div class="dd-kpi">
                <div class="dd-kpi-l">Conversions</div>
                <div class="dd-kpi-v" id="ddConvs">2,842</div>
                <div class="dd-kpi-d" id="ddConvsD">&#8593; +19%</div>
              </div>
              <div class="dd-kpi">
                <div class="dd-kpi-l">EPC</div>
                <div class="dd-kpi-v" id="ddEpc">$4.37</div>
                <div class="dd-kpi-d" id="ddEpcD">&#8593; +14%</div>
              </div>
            </div>

            <div class="dd-bottom">
              <div class="dd-panel">
                <div class="dd-panel-t">Revenue Overview</div>
                <svg viewBox="0 0 320 110" fill="none" style="width:100%;height:110px" aria-hidden="true">
                  <defs>
                    <linearGradient id="ddArea" x1="0" y1="0" x2="0" y2="1">
                      <stop offset="0%" stop-color="#3b82f6" stop-opacity="0.45"/>
                      <stop offset="100%" stop-color="#6366f1" stop-opacity="0.02"/>
                    </linearGradient>
                  </defs>
                  <line x1="0" y1="28" x2="320" y2="28" stroke="rgba(255,255,255,0.06)" stroke-dasharray="3 3"/>
                  <line x1="0" y1="68" x2="320" y2="68" stroke="rgba(255,255,255,0.06)" stroke-dasharray="3 3"/>
                  <path id="ddAreaPath" d="M0 95 L46 84 L92 64 L138 72 L184 44 L230 30 L276 42 L320 18 L320 110 L0 110 Z" fill="url(#ddArea)"/>
                  <path id="ddLinePath" d="M0 95 L46 84 L92 64 L138 72 L184 44 L230 30 L276 42 L320 18" stroke="#60a5fa" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
                  <circle cx="230" cy="30" r="4" fill="#60a5fa" stroke="#0f172a" stroke-width="2"/>
                </svg>
              </div>

              <div class="dd-panel">
                <div class="dd-panel-t">Top Countries</div>
                <div class="geo-row"><span>United States</span><strong>32%</strong></div>
                <div class="geo-row"><span>Canada</span><strong>19%</strong></div>
                <div class="geo-row"><span>United Kingdom</span><strong>12%</strong></div>
                <div class="geo-row"><span>Australia</span><strong>8%</strong></div>
                <div class="geo-row"><span>Germany</span><strong>7%</strong></div>
              </div>
            </div>
          </div>
        </div>

        <!-- Overlapping Light Mobile App Preview -->
        <div class="phone-mock" aria-hidden="true">
          <div class="phone-notch"></div>
          <div class="pm-lbl">Total Revenue</div>
          <div class="pm-val" id="pmRev">$12,430</div>
          <div class="hf-up" id="pmRevD" style="margin-bottom:8px">&#8593; +24%</div>
          <div class="mini-bars" style="height:44px;margin-bottom:10px">
            <span style="height:40%"></span><span style="height:60%"></span><span style="height:50%"></span>
            <span style="height:75%"></span><span style="height:68%"></span><span style="height:95%"></span>
          </div>
          <div class="pm-row"><span>Clicks</span><strong id="pmClicks">48,921</strong></div>
          <div class="pm-row"><span>Conversions</span><strong id="pmConvs">2,842</strong></div>
          <div class="pm-row" style="border-bottom:none"><span>Pending</span><strong id="pmPend">$3,190</strong></div>
          <span class="pm-btn">Request Payout</span>
        </div>
      </div>
    </div>
  </section>

  <!-- FOR ADVERTISERS SECTION -->
  <section class="adv-section" id="advertisers">
    <div class="container adv-grid">
      <div class="adv-globe-box">
        <img src="/assets/img/globe-3d.jpg" alt="Global affiliate reach" class="adv-globe-img">
        <div class="globe-pill">
          <strong>Global Brands</strong>
          <span>Global Audiences &middot; Real Growth</span>
          <div class="avatar-cluster" aria-hidden="true">
            <i style="background:#2563eb">J</i>
            <i style="background:#059669">E</i>
            <i style="background:#7c3aed">R</i>
          </div>
        </div>
      </div>

      <div>
        <span class="kicker">For Advertisers</span>
        <h2 class="sec-title">Reach a Global Audience with Quality Partners</h2>
        <p class="sec-sub" style="margin:12px 0 22px">
          Partner with thousands of affiliates worldwide. Get high-quality traffic, increase your brand awareness, and drive measurable growth.
        </p>
        <a href="/register?role=advertiser" class="btn btn-blue btn-lg">Become an Advertiser &rarr;</a>
      </div>

      <div class="adv-features-2x2">
        <div class="af-card">
          <div class="af-ico" aria-hidden="true">
            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
          </div>
          <div>
            <h4>Global Reach</h4>
            <p>Access affiliates in 150+ countries</p>
          </div>
        </div>

        <div class="af-card">
          <div class="af-ico" aria-hidden="true">
            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/></svg>
          </div>
          <div>
            <h4>Quality Traffic</h4>
            <p>Verified, high-performing partners</p>
          </div>
        </div>

        <div class="af-card">
          <div class="af-ico" aria-hidden="true">
            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
          </div>
          <div>
            <h4>Campaign Management</h4>
            <p>Complete control over your campaigns</p>
          </div>
        </div>

        <div class="af-card">
          <div class="af-ico" aria-hidden="true">
            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><circle cx="12" cy="11" r="2.5"/></svg>
          </div>
          <div>
            <h4>Advanced Tracking</h4>
            <p>Detailed insights and fraud protection</p>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- GRADIENT CTA BANNER -->
  <section class="cta-wrap">
    <div class="container">
      <div class="cta-banner">
        <div>
          <span class="cta-kicker">Join <?= htmlspecialchars($displayBrand) ?> Today</span>
          <h2>Ready to Scale Your Performance?</h2>
          <p>Join thousands of successful affiliates and advertisers who trust <?= htmlspecialchars($displayBrand) ?> to grow their business worldwide.</p>
        </div>
        <div class="cta-btns">
          <a href="/register" class="btn btn-cta-white btn-lg">Join Now &rarr;</a>
          <a href="/register?role=advertiser" class="btn btn-cta-ghost btn-lg">Get Started &rarr;</a>
        </div>
      </div>
    </div>
  </section>
</main>

<!-- DEEP NAVY FOOTER -->
<footer id="contact">
  <div class="container">
    <div class="footer-grid">
      <div>
        <a href="#home" class="brand">
          <svg width="28" height="28" viewBox="0 0 36 36" fill="none" aria-hidden="true">
            <path d="M4 28V9.5C4 7.6 6.2 6.6 7.7 7.8L18 16.5L28.3 7.8C29.8 6.6 32 7.6 32 9.5V28H26.2V16.8L18 23.6L9.8 16.8V28H4Z" fill="#60a5fa"/>
          </svg>
          <span class="brand-word"><?= htmlspecialchars($displayBrand) ?></span>
        </a>
        <p class="footer-desc"><?= htmlspecialchars($footerDesc) ?></p>
        <div class="soc-row">
          <a href="<?= htmlspecialchars($footerSocialLi) ?>" class="soc" title="LinkedIn" aria-label="LinkedIn"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 8a6 6 0 016 6v7h-4v-7a2 2 0 00-2-2 2 2 0 00-2 2v7h-4v-7a6 6 0 016-6z"/><rect x="2" y="9" width="4" height="12"/><circle cx="4" cy="4" r="2"/></svg></a>
          <a href="<?= htmlspecialchars($footerSocialTw) ?>" class="soc" title="X / Twitter" aria-label="Twitter"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4l16 16M20 4L4 20"/></svg></a>
          <a href="<?= htmlspecialchars($footerSocialTg) ?>" target="_blank" rel="noopener noreferrer" class="soc" title="Telegram" aria-label="Telegram"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg></a>
          <a href="<?= htmlspecialchars($footerSocialFb) ?>" class="soc" title="Facebook" aria-label="Facebook"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 2h-3a5 5 0 00-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 011-1h3z"/></svg></a>
        </div>
      </div>

      <div>
        <h4>Platform</h4>
        <ul class="f-list">
          <li><a href="#affiliates">Affiliates</a></li>
          <li><a href="#advertisers">Advertisers</a></li>
          <li><a href="#marketplace">Marketplace</a></li>
          <li><a href="#dashboard">Features</a></li>
          <li><a href="/login">Partner Login</a></li>
        </ul>
      </div>

      <div>
        <h4>Resources</h4>
        <ul class="f-list">
          <li><a href="#dashboard">Analytics Guide</a></li>
          <li><a href="mailto:<?= htmlspecialchars($footerEmail) ?>">Help Center</a></li>
          <li><a href="#marketplace">Top Offers</a></li>
          <li><a href="/dashboard-disclaimers">Disclaimers</a></li>
          <li><a href="https://t.me/<?= htmlspecialchars(ltrim($footerTelegram, '@')) ?>" target="_blank" rel="noopener noreferrer">Telegram Support</a></li>
        </ul>
      </div>

      <div>
        <h4>Company</h4>
        <ul class="f-list">
          <li><a href="#home">About Us</a></li>
          <li><a href="/register">Become a Partner</a></li>
          <li><a href="mailto:<?= htmlspecialchars($footerEmail) ?>">Contact Us</a></li>
          <li><a href="/affiliate-agreement">Affiliate Agreement</a></li>
          <li><a href="/refund-payment-policy">Payment Policy</a></li>
        </ul>
      </div>

      <div>
        <h4>Legal</h4>
        <ul class="f-list">
          <li><a href="/terms-of-service">Terms of Service</a></li>
          <li><a href="/privacy-policy">Privacy Policy</a></li>
          <li><a href="/cookie-policy">Cookie Policy</a></li>
          <li><a href="/gdpr-compliance-policy">Compliance</a></li>
          <li><a href="/anti-fraud-policy">Anti-Fraud Policy</a></li>
        </ul>
      </div>

      <div>
        <h4>Stay Updated</h4>
        <p style="font-size:12.5px;color:#94a3b8">Get the latest offers, payout bumps, and performance tips.</p>
        <form class="news-form" action="/register" method="get">
          <input type="email" name="email" class="news-input" placeholder="Enter your email" aria-label="Email address" required>
          <button type="submit" class="news-btn" aria-label="Subscribe">&rarr;</button>
        </form>
      </div>
    </div>

    <div class="footer-copy">
      <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($displayBrand) ?>. <?= htmlspecialchars($footerCopyright) ?></span>
      <span><?= htmlspecialchars($footerEmail) ?> &middot; <?= htmlspecialchars($footerLocation) ?></span>
    </div>
  </div>
</footer>

<!-- Offer Preview Modal -->
<dialog class="offer-dlg" id="offerDlg" aria-labelledby="oTitle">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:12px">
    <div>
      <span class="kicker" id="oCat">Category</span>
      <h3 id="oTitle" style="font-size:20px;font-weight:800;color:var(--navy)">Offer</h3>
    </div>
    <button type="button" id="oClose" style="background:#f1f5f9;border:none;width:32px;height:32px;border-radius:8px;font-size:18px;cursor:pointer" aria-label="Close">&times;</button>
  </div>
  <p id="oDesc" style="font-size:14px;color:var(--muted);line-height:1.65;margin-bottom:16px"></p>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:20px">
    <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:10px 12px">
      <div style="font-size:11px;color:var(--muted)">CPA Payout</div>
      <strong id="oPay" style="font-size:18px;color:var(--emerald-dark)">$0</strong>
    </div>
    <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:10px 12px">
      <div style="font-size:11px;color:var(--muted)">GEO Targeting</div>
      <strong id="oGeo" style="font-size:13.5px;color:var(--navy)">Global</strong>
    </div>
    <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:10px 12px">
      <div style="font-size:11px;color:var(--muted)">Conversion Type</div>
      <strong id="oType" style="font-size:13px;color:var(--navy)">CPA</strong>
    </div>
    <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:10px 12px">
      <div style="font-size:11px;color:var(--muted)">Avg. Conv. Rate</div>
      <strong id="oCr" style="font-size:13.5px;color:var(--blue)">6.5%</strong>
    </div>
  </div>
  <div style="display:flex;justify-content:flex-end;gap:10px">
    <button type="button" class="btn btn-white-outline" id="oCancel">Close</button>
    <a href="/register" class="btn btn-blue">Promote Offer &rarr;</a>
  </div>
</dialog>

<script>
(function () {
  var nav = document.getElementById('navbar');
  var btn = document.getElementById('menuBtn');

  window.addEventListener('scroll', function () {
    nav.classList.toggle('scrolled', window.scrollY > 12);
  }, { passive: true });

  if (btn) {
    btn.addEventListener('click', function () {
      var open = nav.classList.toggle('open');
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.querySelectorAll('#mobileDrawer a').forEach(function (a) {
      a.addEventListener('click', function () {
        nav.classList.remove('open');
        btn.setAttribute('aria-expanded', 'false');
      });
    });
  }

  // Marketplace Category Filter
  var catBtns = document.querySelectorAll('.cat-pill');
  var cards = document.querySelectorAll('#offersGrid .offer-card');
  catBtns.forEach(function (b) {
    b.addEventListener('click', function () {
      var c = b.getAttribute('data-cat');
      catBtns.forEach(function (x) { x.classList.toggle('active', x === b); });
      cards.forEach(function (card) {
        card.hidden = !(c === 'All' || card.getAttribute('data-category') === c);
      });
    });
  });

  // Offer Preview Modal
  var dlg = document.getElementById('offerDlg');
  if (dlg && typeof dlg.showModal === 'function') {
    document.querySelectorAll('.offer-detail-btn').forEach(function (b) {
      b.addEventListener('click', function () {
        document.getElementById('oTitle').textContent = b.dataset.name;
        document.getElementById('oCat').textContent = b.dataset.cat;
        document.getElementById('oDesc').textContent = b.dataset.desc;
        document.getElementById('oPay').textContent = b.dataset.payout;
        document.getElementById('oGeo').textContent = b.dataset.geo;
        document.getElementById('oType').textContent = b.dataset.type;
        document.getElementById('oCr').textContent = b.dataset.cr;
        dlg.showModal();
      });
    });
    var close = function () { dlg.close(); };
    document.getElementById('oClose').addEventListener('click', close);
    document.getElementById('oCancel').addEventListener('click', close);
    dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
  }

  // Interactive Dark Dashboard Timeframe Switcher (7D / 30D / 90D)
  var ranges = {
    '7d':  { rev: '$3,840',  revD: '↑ +18%', clicks: '12,410', clicksD: '↑ +21%', convs: '742',   convsD: '↑ +15%', epc: '$4.12', epcD: '↑ +9%',  pend: '$1,120', line: 'M0 90 L46 78 L92 70 L138 62 L184 52 L230 38 L276 30 L320 22' },
    '30d': { rev: '$12,430', revD: '↑ +24%', clicks: '48,921', clicksD: '↑ +32%', convs: '2,842', convsD: '↑ +19%', epc: '$4.37', epcD: '↑ +14%', pend: '$3,190', line: 'M0 95 L46 84 L92 64 L138 72 L184 44 L230 30 L276 42 L320 18' },
    '90d': { rev: '$38,910', revD: '↑ +41%', clicks: '146,200',clicksD: '↑ +39%', convs: '8,640', convsD: '↑ +34%', epc: '$4.68', epcD: '↑ +22%', pend: '$6,480', line: 'M0 98 L46 88 L92 74 L138 58 L184 48 L230 28 L276 20 L320 10' }
  };
  document.querySelectorAll('.dd-rbtn').forEach(function (rb) {
    rb.addEventListener('click', function () {
      var d = ranges[rb.getAttribute('data-range')];
      if (!d) return;
      document.querySelectorAll('.dd-rbtn').forEach(function (x) { x.classList.toggle('active', x === rb); });
      document.getElementById('ddRev').textContent = d.rev;
      document.getElementById('ddRevD').textContent = d.revD;
      document.getElementById('ddClicks').textContent = d.clicks;
      document.getElementById('ddClicksD').textContent = d.clicksD;
      document.getElementById('ddConvs').textContent = d.convs;
      document.getElementById('ddConvsD').textContent = d.convsD;
      document.getElementById('ddEpc').textContent = d.epc;
      document.getElementById('ddEpcD').textContent = d.epcD;
      document.getElementById('pmRev').textContent = d.rev;
      document.getElementById('pmRevD').textContent = d.revD;
      document.getElementById('pmClicks').textContent = d.clicks;
      document.getElementById('pmConvs').textContent = d.convs;
      document.getElementById('pmPend').textContent = d.pend;
      document.getElementById('ddLinePath').setAttribute('d', d.line);
      document.getElementById('ddAreaPath').setAttribute('d', d.line + ' L320 110 L0 110 Z');
    });
  });

  // Subtle Desktop Hero Parallax + Animated Counters (Respecting Reduced Motion)
  var allowMotion = window.matchMedia('(prefers-reduced-motion: no-preference)').matches;
  var finePointer = window.matchMedia('(pointer: fine)').matches;

  if (allowMotion && finePointer) {
    var stage = document.getElementById('heroStage');
    var floats = document.querySelectorAll('[data-parallax]');
    if (stage && floats.length) {
      stage.addEventListener('mousemove', function (e) {
        var r = stage.getBoundingClientRect();
        var nx = (e.clientX - r.left) / r.width - 0.5;
        var ny = (e.clientY - r.top) / r.height - 0.5;
        floats.forEach(function (el) {
          var depth = parseFloat(el.getAttribute('data-parallax')) || 10;
          el.style.transform = 'translate3d(' + (nx * depth).toFixed(1) + 'px,' + (ny * depth).toFixed(1) + 'px,0)';
        });
      });
      stage.addEventListener('mouseleave', function () {
        floats.forEach(function (el) { el.style.transform = 'translate3d(0,0,0)'; });
      });
    }
  }

  if (allowMotion && 'IntersectionObserver' in window) {
    var counterIO = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (!en.isIntersecting) return;
        var el = en.target;
        var target = parseInt(el.getAttribute('data-counter'), 10);
        var suffix = el.getAttribute('data-suffix') || '';
        var start = performance.now();
        function step(now) {
          var p = Math.min((now - start) / 950, 1);
          var ease = 1 - Math.pow(1 - p, 3);
          el.textContent = Math.round(target * ease).toLocaleString() + suffix;
          if (p < 1) requestAnimationFrame(step);
        }
        requestAnimationFrame(step);
        counterIO.unobserve(el);
      });
    }, { threshold: 0.3 });
    document.querySelectorAll('[data-counter]').forEach(function (c) { counterIO.observe(c); });
  }
})();
</script>
<?php if (class_exists('SeoManager')) SeoManager::renderFooter('/'); ?>
</body>
</html>
