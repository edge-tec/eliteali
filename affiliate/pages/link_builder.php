<?php
$db = db();
$affId = $user['id'];
$siteUrl = SITE_URL;

// Active campaigns for this affiliate
$campaigns = $db->prepare("SELECT c.id, o.name as offer_name, o.payout, o.payout_type, o.geo_targets, o.category
    FROM campaigns c JOIN offers o ON c.offer_id=o.id
    WHERE c.affiliate_id=? AND c.status='active'
    ORDER BY o.name ASC");
$campaigns->execute([$affId]);
$campaigns = $campaigns->fetchAll();

// Active smartlinks for this affiliate
$smartlinks = $db->prepare("SELECT sl.id, sl.name, sl.slug FROM smartlinks sl
    WHERE sl.status='active' AND (sl.type='global' OR (sl.type='custom' AND sl.affiliate_id=?))
    ORDER BY sl.name ASC");
$smartlinks->execute([$affId]);
$smartlinks = $smartlinks->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Link Builder</h1>
    <p>Build custom tracking links with sub-parameters for any of your campaigns.</p>
  </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:24px;align-items:start">

  <!-- Builder Form -->
  <div>
    <!-- Campaign / Smartlink Type Selector -->
    <div class="card" style="margin-bottom:20px">
      <div class="card-header"><span class="card-title">1. Select Link Type</span></div>
      <div class="card-body" style="padding:20px">
        <div style="display:flex;gap:10px">
          <label style="flex:1;cursor:pointer">
            <input type="radio" name="link_type_radio" value="campaign" id="type_campaign" style="display:none" checked>
            <div class="link-type-card active" id="card_campaign" style="border:2px solid var(--primary);border-radius:10px;padding:16px;text-align:center;transition:.2s">
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color:var(--primary)"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
              <div style="font-weight:600;margin-top:8px;font-size:14px">Campaign Link</div>
              <div style="font-size:11px;color:var(--text-muted);margin-top:4px">Standard 302 redirect link</div>
            </div>
          </label>
          <label style="flex:1;cursor:pointer">
            <input type="radio" name="link_type_radio" value="direct" id="type_direct" style="display:none">
            <div class="link-type-card" id="card_direct" style="border:2px solid var(--border);border-radius:10px;padding:16px;text-align:center;transition:.2s">
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color:var(--yellow)"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
              <div style="font-weight:600;margin-top:8px;font-size:14px">Direct Tracking</div>
              <div style="font-size:11px;color:var(--text-muted);margin-top:4px">Google / FB / TikTok Ads</div>
            </div>
          </label>
          <label style="flex:1;cursor:pointer">
            <input type="radio" name="link_type_radio" value="smartlink" id="type_smartlink" style="display:none">
            <div class="link-type-card" id="card_smartlink" style="border:2px solid var(--border);border-radius:10px;padding:16px;text-align:center;transition:.2s">
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color:var(--cyan)"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg>
              <div style="font-weight:600;margin-top:8px;font-size:14px">Smartlink</div>
              <div style="font-size:11px;color:var(--text-muted);margin-top:4px">Auto offer rotation</div>
            </div>
          </label>
        </div>
      </div>
    </div>

    <!-- Campaign Picker -->
    <div id="section_campaign" class="card" style="margin-bottom:20px">
      <div class="card-header"><span class="card-title">2. Choose Campaign</span></div>
      <div class="card-body" style="padding:20px">
        <?php if (empty($campaigns)): ?>
        <div class="empty-state" style="padding:20px">
          <p>No active campaigns. <a href="/affiliate/offers">Browse offers</a> to get started.</p>
        </div>
        <?php else: ?>
        <select id="campaign_select" class="form-select" style="width:100%">
          <option value="">— Select a campaign —</option>
          <?php foreach ($campaigns as $c): ?>
          <option value="<?= $c['id'] ?>"
            data-base="<?= e(getTrackingDomain() . '/go/' . $c['id']) ?>"
            data-name="<?= e($c['offer_name']) ?>"
            data-payout="<?= ($c['payout_type'] ?? '') === 'RevShare' ? 'RevShare' : e(formatMoney($c['payout'])) ?>"
            data-type="<?= e($c['payout_type']) ?>"
            data-geo="<?= e($c['geo_targets']) ?>">
            <?= e($c['offer_name']) ?>
          </option>
          <?php endforeach; ?>
        </select>
        <div id="campaign_info" style="display:none;margin-top:12px;padding:12px;background:var(--bg-secondary);border-radius:8px;font-size:13px">
          <div style="display:flex;gap:16px;flex-wrap:wrap">
            <span>Payout: <strong id="ci_payout" class="text-success"></strong></span>
            <span>Type: <strong id="ci_type"></strong></span>
            <span id="ci_geo_wrap">GEO: <strong id="ci_geo"></strong></span>
          </div>
        </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- Smartlink Picker -->
    <div id="section_smartlink" class="card" style="display:none;margin-bottom:20px">
      <div class="card-header"><span class="card-title">2. Choose Smartlink</span></div>
      <div class="card-body" style="padding:20px">
        <?php if (empty($smartlinks)): ?>
        <div class="empty-state" style="padding:20px">
          <p>No smartlinks available. Contact your manager.</p>
        </div>
        <?php else: ?>
        <select id="smartlink_select" class="form-select" style="width:100%">
          <option value="">— Select a smartlink —</option>
          <?php foreach ($smartlinks as $sl): ?>
          <option value="<?= $sl['id'] ?>"
            data-base="<?= e(getTrackingDomain() . '/s/' . $sl['slug']) ?>"
            data-name="<?= e($sl['name']) ?>">
            <?= e($sl['name']) ?>
          </option>
          <?php endforeach; ?>
        </select>
        <?php endif; ?>
      </div>
    </div>

    <!-- Sub Parameters -->
    <div class="card" style="margin-bottom:20px">
      <div class="card-header"><span class="card-title">3. Sub Parameters <span style="font-size:11px;font-weight:400;color:var(--text-muted)">(optional)</span></span></div>
      <div class="card-body" style="padding:20px">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
          <?php foreach ([
            'click_id' => '{click_id} from your tracker',
            'sub_id_1' => '{aff_id} from your tracker',
            'sub1' => 'Sub1 (e.g. source)',
            'sub2' => 'Sub2 (e.g. campaign)',
            'sub3' => 'Sub3 (e.g. creative)',
            'sub4' => 'Sub4 (e.g. placement)',
            'sub5' => 'Sub5 (e.g. keyword)',
          ] as $key => $placeholder):
            $defaultVal = $key === 'click_id' ? '{click_id}' : ($key === 'sub_id_1' ? '{aff_id}' : '');
          ?>
          <div>
            <label class="form-label" style="font-size:12px;color:var(--text-muted)"><?= strtoupper($key) ?></label>
            <input type="text" id="param_<?= $key ?>" class="form-control sub-param" data-param="<?= $key ?>"
              placeholder="<?= $placeholder ?>" value="<?= e($defaultVal) ?>" style="font-size:13px">
          </div>
          <?php endforeach; ?>
        </div>
        <div style="margin-top:12px;padding-top:12px;border-top:1px solid var(--border)">
          <p style="font-size:12px;color:var(--text-muted);margin:0">Use <code>{click_id}</code> and <code>{aff_id}</code> as macros so your tracker can fill in real values when traffic arrives. Leave a field blank to omit it from the link.</p>
        </div>
      </div>
    </div>
  </div>

  <!-- Live Preview -->
  <div style="position:sticky;top:80px">
    <div class="card">
      <div class="card-header">
        <span class="card-title">Generated Link</span>
        <span id="preview_badge" style="font-size:11px;color:var(--text-muted)">Select a campaign above</span>
      </div>
      <div class="card-body" style="padding:20px">

        <div id="preview_empty" style="text-align:center;padding:40px 20px;color:var(--text-muted)">
          <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="opacity:.4;margin-bottom:12px"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg>
          <p style="font-size:13px;margin:0">Select a campaign or smartlink to generate your link</p>
        </div>

        <div id="preview_content" style="display:none">
          <!-- Standard Redirect Link Wrap -->
          <div id="redirect_link_wrap">
            <div style="margin-bottom:16px">
              <label style="font-size:12px;color:var(--text-muted);font-weight:500;margin-bottom:6px;display:block">Your Tracking Link</label>
              <div class="copy-field">
                <input type="text" id="generated_link" class="form-control" style="font-size:12px;font-family:monospace" readonly>
                <button class="btn btn-primary btn-sm" id="copy_link_btn">
                  <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
                  Copy
                </button>
              </div>
            </div>

            <!-- URL Breakdown -->
            <div id="url_breakdown" style="background:var(--bg-secondary);border-radius:8px;padding:14px;font-size:12px">
              <div style="font-weight:600;margin-bottom:8px;color:var(--text-secondary)">URL Breakdown</div>
              <div id="breakdown_rows" style="display:flex;flex-direction:column;gap:6px"></div>
            </div>
          </div>

          <!-- Direct / No-Redirect Tracking Wrap -->
          <div id="direct_tracking_wrap" style="display:none">
            <div style="background:rgba(234,179,8,.08);border:1px solid rgba(234,179,8,.25);border-radius:8px;padding:12px;margin-bottom:14px;font-size:12px;color:var(--yellow)">
              ⚡ <strong>Compliant for Google, Facebook & TikTok Ads:</strong> No 302 redirects. Place this snippet on your custom landing page to automatically capture click IDs, UTMs, and traffic source without getting ad accounts banned.
            </div>

            <div style="margin-bottom:14px">
              <label style="font-size:11px;font-weight:600;color:var(--text-muted);display:block;margin-bottom:4px">1. Add to Landing Page &lt;head&gt;</label>
              <div class="copy-field">
                <input type="text" id="direct_pixel_code" class="form-control mono" style="font-size:11px" readonly>
                <button type="button" class="btn btn-primary btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('direct_pixel_code').value)">Copy</button>
              </div>
            </div>

            <div style="margin-bottom:14px">
              <label style="font-size:11px;font-weight:600;color:var(--text-muted);display:block;margin-bottom:4px">2. CTA Button on Your Lander</label>
              <div style="background:var(--bg-secondary);padding:10px;border-radius:6px;font-family:monospace;font-size:11px;color:var(--cyan);word-break:break-all">
                &lt;a href="#" data-edgecash-cta&gt;Get Started / Claim Offer&lt;/a&gt;
              </div>
              <small style="color:var(--text-muted)">The SDK automatically updates the CTA button's destination URL with all tracking parameters and click ID.</small>
            </div>

            <div>
              <label style="font-size:11px;font-weight:600;color:var(--text-muted);display:block;margin-bottom:4px">3. Client-Side Conversion Firing (Optional)</label>
              <div style="background:var(--bg-secondary);padding:10px;border-radius:6px;font-family:monospace;font-size:11px;color:var(--green);word-break:break-all">
                EdgeCash.conversion({ goal: 'lead' });
              </div>
            </div>
          </div>

          <div style="margin-top:16px;display:flex;gap:8px">
            <button class="btn btn-secondary btn-sm" id="reset_btn" style="flex:1">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 102.13-9.36L1 10"/></svg>
              Reset
            </button>
          </div>
        </div>

      </div>
    </div>

    <!-- Quick Reference -->
    <div class="card" style="margin-top:16px">
      <div class="card-header"><span class="card-title">Sub Parameter Guide</span></div>
      <div class="card-body" style="padding:16px">
        <table style="width:100%;font-size:12px;border-collapse:collapse">
          <thead><tr style="color:var(--text-muted)"><th style="text-align:left;padding:4px 0">Parameter</th><th style="text-align:left;padding:4px 0">Common Usage</th></tr></thead>
          <tbody>
            <?php foreach ([
              ['click_id', "Your tracker's click ID — echoed back on conversion postback"],
              ['sub_id_1', 'Your affiliate ID inside your tracker'],
              ['sub1', 'Traffic source (facebook, google, tiktok)'],
              ['sub2', 'Campaign name or ID'],
              ['sub3', 'Ad creative or banner ID'],
              ['sub4', 'Placement or ad set'],
              ['sub5', 'Keyword or audience'],
            ] as [$p, $desc]): ?>
            <tr style="border-top:1px solid var(--border)">
              <td style="padding:7px 0"><code style="background:var(--bg-tertiary);padding:2px 7px;border-radius:4px;color:var(--primary)"><?= $p ?></code></td>
              <td style="padding:7px 0;color:var(--text-muted)"><?= $desc ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<script>
(function() {
  let baseUrl = '';
  let linkType = 'campaign';

  // Type toggle
  document.querySelectorAll('input[name="link_type_radio"]').forEach(function(radio) {
    radio.addEventListener('change', function() {
      linkType = this.value;
      document.getElementById('section_campaign').style.display = (linkType === 'campaign' || linkType === 'direct') ? '' : 'none';
      document.getElementById('section_smartlink').style.display = linkType === 'smartlink' ? '' : 'none';
      document.getElementById('card_campaign').style.borderColor = linkType === 'campaign' ? 'var(--primary)' : 'var(--border)';
      document.getElementById('card_direct').style.borderColor = linkType === 'direct' ? 'var(--yellow)' : 'var(--border)';
      document.getElementById('card_smartlink').style.borderColor = linkType === 'smartlink' ? 'var(--cyan)' : 'var(--border)';
      if (linkType === 'direct' || linkType === 'campaign') {
        var cs = document.getElementById('campaign_select');
        if (cs && cs.value) {
          var opt = cs.options[cs.selectedIndex];
          baseUrl = opt.dataset.base || '';
        }
      } else if (linkType === 'smartlink') {
        var ss = document.getElementById('smartlink_select');
        if (ss && ss.value) {
          var opt = ss.options[ss.selectedIndex];
          baseUrl = opt.dataset.base || '';
        }
      }
      updatePreview();
    });
  });

  // Campaign select
  var camSel = document.getElementById('campaign_select');
  if (camSel) {
    camSel.addEventListener('change', function() {
      var opt = this.options[this.selectedIndex];
      baseUrl = opt.dataset.base || '';
      var info = document.getElementById('campaign_info');
      if (baseUrl) {
        document.getElementById('ci_payout').textContent = opt.dataset.payout;
        document.getElementById('ci_type').textContent = opt.dataset.type;
        var geo = opt.dataset.geo;
        if (geo) {
          document.getElementById('ci_geo').textContent = geo;
          document.getElementById('ci_geo_wrap').style.display = '';
        } else {
          document.getElementById('ci_geo_wrap').style.display = 'none';
        }
        info.style.display = '';
        document.getElementById('preview_badge').textContent = opt.dataset.name;
      } else {
        info.style.display = 'none';
        document.getElementById('preview_badge').textContent = 'Select a campaign above';
      }
      updatePreview();
    });
  }

  // Smartlink select
  var slSel = document.getElementById('smartlink_select');
  if (slSel) {
    slSel.addEventListener('change', function() {
      var opt = this.options[this.selectedIndex];
      baseUrl = opt.dataset.base || '';
      document.getElementById('preview_badge').textContent = baseUrl ? opt.dataset.name : 'Select a smartlink above';
      updatePreview();
    });
  }

  // Sub param inputs
  document.querySelectorAll('.sub-param').forEach(function(inp) {
    inp.addEventListener('input', updatePreview);
  });

  function getParams() {
    var params = {};
    document.querySelectorAll('.sub-param').forEach(function(inp) {
      var val = inp.value.trim();
      if (val) params[inp.dataset.param] = val;
    });
    return params;
  }

  // Build a query-string that keeps macro placeholders like {click_id} and {aff_id}
  // in readable, unencoded form. Regular values are still safely encoded so URLs
  // remain valid. Only the { and } delimiters of macros are preserved raw.
  function buildMacroSafeQS(params) {
    return Object.entries(params).map(function(kv) {
      var key = encodeURIComponent(kv[0]);
      var val = kv[1];
      // Split on macro tokens, encode everything that isn't a macro.
      var encoded = val.replace(/([^{}]+)|(\{[^{}]*\})/g, function(_, plain, macro) {
        return macro ? macro : encodeURIComponent(plain);
      });
      return key + '=' + encoded;
    }).join('&');
  }

  function updatePreview() {
    var empty = document.getElementById('preview_empty');
    var content = document.getElementById('preview_content');
    if (!baseUrl) {
      empty.style.display = '';
      content.style.display = 'none';
      return;
    }
    empty.style.display = 'none';
    content.style.display = '';

    var redirectWrap = document.getElementById('redirect_link_wrap');
    var directWrap = document.getElementById('direct_tracking_wrap');

    if (linkType === 'direct') {
      if (redirectWrap) redirectWrap.style.display = 'none';
      if (directWrap) directWrap.style.display = '';
      var campId = document.getElementById('campaign_select')?.value || '1';
      var domain = '<?= getTrackingDomain() ?>';
      var snippet = `<script src="${domain}/assets/js/edgecash-sdk.js" data-campaign="${campId}" data-domain="${domain}" data-cookie-days="30" async><\/script>`;
      var pixelInp = document.getElementById('direct_pixel_code');
      if (pixelInp) pixelInp.value = snippet;
      return;
    }

    if (redirectWrap) redirectWrap.style.display = '';
    if (directWrap) directWrap.style.display = 'none';

    var params = getParams();
    var entries = Object.entries(params);
    var qs = buildMacroSafeQS(params);
    var full = entries.length > 0 ? baseUrl + '?' + qs : baseUrl;

    document.getElementById('generated_link').value = full;

    // Breakdown
    var rows = document.getElementById('breakdown_rows');
    rows.innerHTML = '';
    var base = document.createElement('div');
    base.style.cssText = 'display:flex;gap:8px;align-items:baseline';
    base.innerHTML = '<span style="color:var(--text-muted);width:60px;flex-shrink:0">Base URL</span><span style="color:var(--cyan);word-break:break-all">' + escHtml(baseUrl) + '</span>';
    rows.appendChild(base);
    Object.entries(params).forEach(function(kv) {
      var row = document.createElement('div');
      row.style.cssText = 'display:flex;gap:8px;align-items:baseline';
      row.innerHTML = '<span style="color:var(--text-muted);width:60px;flex-shrink:0">' + escHtml(kv[0]) + '</span><span style="color:var(--green)">' + escHtml(kv[1]) + '</span>';
      rows.appendChild(row);
    });
  }

  function escHtml(s) {
    return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }

  // Copy button
  document.getElementById('copy_link_btn').addEventListener('click', function() {
    var inp = document.getElementById('generated_link');
    inp.select();
    try { document.execCommand('copy'); } catch(e) {}
    var btn = this;
    var orig = btn.innerHTML;
    btn.innerHTML = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg> Copied!';
    btn.style.background = 'var(--green)';
    setTimeout(function() { btn.innerHTML = orig; btn.style.background = ''; }, 2000);
  });

  // Reset
  document.getElementById('reset_btn').addEventListener('click', function() {
    document.querySelectorAll('.sub-param').forEach(function(inp) { inp.value = ''; });
    if (camSel) { camSel.value = ''; document.getElementById('campaign_info').style.display = 'none'; }
    if (slSel) slSel.value = '';
    baseUrl = '';
    document.getElementById('preview_badge').textContent = 'Select a campaign above';
    updatePreview();
  });
})();
</script>
