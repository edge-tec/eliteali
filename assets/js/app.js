/* eliteali.com - Main Application JavaScript */
'use strict';

// ── Global App Object ──
const App = {
  init() {
    this.initTheme();
    this.initSidebar();
    this.initModals();
    this.initTabs();
    this.initDropdowns();
    this.initCopyFields();
    this.initForms();
    this.initCharts();
    this.initChat();
    this.initNotifications();
    this.initDataTables();
    this.initToasts();
    console.log('eliteali.com initialized');
  },

  // ── Theme Init — sync body class with current data-theme (set by PHP from cookie) ──
  initTheme() {
    const theme = document.documentElement.getAttribute('data-theme') || 'dark';
    // Ensure body class matches what PHP already rendered (no visual change, just keeps CSS in sync)
    document.body.classList.remove('theme-dark', 'theme-light');
    document.body.classList.add('theme-' + theme);
  },

  // ── Sidebar ──
  initSidebar() {
    const sidebar = document.querySelector('.sidebar');
    const overlay = document.querySelector('.sidebar-overlay');
    const hamburger = document.querySelector('.hamburger');

    if (!sidebar) return;

    hamburger?.addEventListener('click', () => {
      sidebar.classList.toggle('open');
      overlay?.classList.toggle('active');
    });

    overlay?.addEventListener('click', () => {
      sidebar.classList.remove('open');
      overlay.classList.remove('active');
    });
  },

  // ── Modals ──
  initModals() {
    document.querySelectorAll('[data-modal]').forEach(trigger => {
      trigger.addEventListener('click', e => {
        e.preventDefault();
        const id = trigger.dataset.modal;
        this.openModal(id);
      });
    });

    document.querySelectorAll('.modal-overlay').forEach(overlay => {
      overlay.addEventListener('click', e => {
        if (e.target === overlay) this.closeModal(overlay);
      });
    });

    document.querySelectorAll('.modal-close').forEach(btn => {
      btn.addEventListener('click', () => {
        this.closeModal(btn.closest('.modal-overlay'));
      });
    });

    document.addEventListener('keydown', e => {
      if (e.key === 'Escape') {
        document.querySelectorAll('.modal-overlay.active').forEach(m => this.closeModal(m));
      }
    });
  },

  openModal(id) {
    const modal = document.getElementById(id);
    if (modal) {
      // Reparent to body to escape any ancestor that creates a containing block
      // for position:fixed (will-change/transform/filter on cards, table cells, etc.)
      if (modal.parentElement !== document.body) {
        document.body.appendChild(modal);
      }
      modal.classList.add('active');
      document.body.style.overflow = 'hidden';
    }
  },

  closeModal(overlayEl) {
    if (overlayEl) {
      overlayEl.classList.remove('active');
      document.body.style.overflow = '';
    }
  },

  // ── Tabs ──
  initTabs() {
    document.querySelectorAll('.tab-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        const group = btn.closest('[data-tabs]') || btn.parentElement;
        const target = btn.dataset.tab;

        group.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');

        const container = group.closest('.tabs-container') || document;
        container.querySelectorAll('.tab-content').forEach(c => {
          c.classList.toggle('active', c.id === target);
        });
      });
    });
  },

  // ── Dropdowns ──
  initDropdowns() {
    document.querySelectorAll('[data-dropdown]').forEach(trigger => {
      trigger.addEventListener('click', e => {
        e.stopPropagation();
        const id = trigger.dataset.dropdown;
        const menu = document.getElementById(id);
        if (!menu) return;

        document.querySelectorAll('.dropdown-menu.open').forEach(m => {
          if (m !== menu) m.classList.remove('open');
        });
        menu.classList.toggle('open');
      });
    });

    document.addEventListener('click', () => {
      document.querySelectorAll('.dropdown-menu.open').forEach(m => m.classList.remove('open'));
      document.querySelectorAll('.notif-dropdown.open').forEach(m => m.classList.remove('open'));
    });
  },

  // ── Copy Fields ──
  initCopyFields() {
    document.querySelectorAll('[data-copy]').forEach(btn => {
      btn.addEventListener('click', () => {
        const target = document.getElementById(btn.dataset.copy) || document.querySelector(btn.dataset.copy);
        const text = target ? (target.value || target.textContent) : btn.dataset.copyText;

        navigator.clipboard.writeText(text.trim()).then(() => {
          const orig = btn.innerHTML;
          btn.innerHTML = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 6L9 17l-5-5"/></svg> Copied!';
          btn.style.color = '#10b981';
          setTimeout(() => { btn.innerHTML = orig; btn.style.color = ''; }, 2000);
        });
      });
    });
  },

  // ── Forms ──
  initForms() {
    // Custom checkboxes
    document.querySelectorAll('.form-check').forEach(check => {
      const input = check.querySelector('input');
      const indicator = check.querySelector('.form-check-indicator');
      if (input && indicator) {
        check.addEventListener('click', () => {
          input.checked = !input.checked;
          input.dispatchEvent(new Event('change'));
        });
      }
    });

    // Auto-submit on filter change
    document.querySelectorAll('[data-auto-submit]').forEach(el => {
      el.addEventListener('change', () => {
        el.closest('form')?.submit();
      });
    });

    // Confirm delete
    document.querySelectorAll('[data-confirm]').forEach(el => {
      el.addEventListener('click', e => {
        if (!confirm(el.dataset.confirm || 'Are you sure?')) {
          e.preventDefault();
          e.stopPropagation();
        }
      });
    });

    // Form loading state — defer disabling so the submit button's name/value
    // is still included in form data and submission isn't cancelled.
    document.querySelectorAll('form[data-loading]').forEach(form => {
      form.addEventListener('submit', () => {
        const btn = form.querySelector('[type="submit"]');
        if (!btn) return;
        const orig = btn.innerHTML;
        // Defer to next tick so the form submission has already been initiated
        setTimeout(() => {
          btn.disabled = true;
          btn.innerHTML = '<span class="spinner"></span> Processing...';
        }, 0);
        // Safety net — if for any reason the page doesn't navigate within 10s,
        // re-enable the button so the user can retry.
        setTimeout(() => {
          btn.disabled = false;
          btn.innerHTML = orig;
        }, 10000);
      });
    });
  },

  // ── Charts (Chart.js) ──
  initCharts() {
    Chart.defaults.color = '#64748b';
    Chart.defaults.borderColor = '#1e2a3a';
    Chart.defaults.font.family = 'Inter, sans-serif';
    Chart.defaults.font.size = 12;

    const isLight = (document.documentElement.getAttribute('data-theme') === 'light' || document.body.classList.contains('theme-light'));
    const gridColor = isLight ? 'rgba(148,163,184,0.18)' : 'rgba(148,163,184,0.12)';
    const tickColor = isLight ? '#64748b' : '#94a3b8';
    const cardBg    = isLight ? '#ffffff' : '#151e32';
    const tipOpts   = {
      backgroundColor: isLight ? '#ffffff' : '#0f172a',
      borderColor: isLight ? '#e2e8f0' : '#334155',
      borderWidth: 1,
      titleColor: isLight ? '#0f172a' : '#f1f5f9',
      bodyColor: isLight ? '#334155' : '#cbd5e1',
      padding: 12,
      cornerRadius: 10,
      usePointStyle: true,
      boxPadding: 5,
    };

    // ── Performance Trend chart (multi-metric + line/bar toggle) ──
    const perfCtx = document.getElementById('perfTrendChart');
    if (perfCtx && window.chartData?.perf) {
      let perfInstance = null;
      let currentType = 'line';

      const metricCfg = {
        clicks:      { label: 'Clicks',      key: 'clicks',      color: '#2563eb', isMoney: false },
        conversions: { label: 'Conversions', key: 'conversions', color: '#10b981', isMoney: false },
        revenue:     { label: 'Revenue',     key: 'revenue',     color: '#7c3aed', isMoney: true  },
        payout:      { label: 'Payout',      key: 'payout',      color: '#f59e0b', isMoney: true  },
      };

      const makeGrad = (ctx2d, hex) => {
        const g = ctx2d.createLinearGradient(0, 0, 0, 260);
        g.addColorStop(0, hex + '30');
        g.addColorStop(1, hex + '02');
        return g;
      };

      const buildPerfChart = (type) => {
        if (perfInstance) perfInstance.destroy();
        const isBar = type === 'bar';
        const c2d = perfCtx.getContext('2d');

        const datasets = Object.values(metricCfg).map((cfg) => {
          const raw = (window.chartData.perf[cfg.key] || []).map(v => Number(v) || 0);
          const hex = cfg.color;
          return {
            label: cfg.label,
            data: raw,
            borderColor: hex,
            backgroundColor: isBar ? hex + 'cc' : makeGrad(c2d, hex),
            borderWidth: isBar ? 0 : 2.5,
            fill: !isBar,
            tension: 0.42,
            pointRadius: isBar ? 0 : 3.5,
            pointHoverRadius: 6,
            pointBackgroundColor: '#ffffff',
            pointBorderColor: hex,
            pointBorderWidth: 2,
            borderRadius: isBar ? 6 : 0,
            yAxisID: cfg.isMoney ? 'yMoney' : 'yCount',
          };
        });

        perfInstance = new Chart(perfCtx, {
          type: type,
          data: {
            labels: window.chartData.perf.labels || [],
            datasets: datasets
          },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
              legend: {
                display: true,
                position: 'top',
                align: 'end',
                labels: { usePointStyle: true, pointStyle: 'circle', boxWidth: 7, boxHeight: 7, padding: 16, color: tickColor, font: { size: 12, weight: '600' } }
              },
              tooltip: {
                ...tipOpts,
                callbacks: {
                  label: (ctx) => {
                    const cfg = Object.values(metricCfg)[ctx.datasetIndex];
                    return cfg.isMoney
                      ? ' ' + cfg.label + ': $' + (ctx.parsed.y || 0).toFixed(2)
                      : ' ' + cfg.label + ': ' + (ctx.parsed.y || 0).toLocaleString();
                  }
                }
              }
            },
            scales: {
              x: { grid: { display: false }, border: { display: false }, ticks: { color: tickColor, font: { size: 11 }, maxRotation: 0, autoSkip: true, maxTicksLimit: 10 } },
              yCount: {
                type: 'linear',
                display: true,
                position: 'left',
                border: { display: false },
                grid: { color: gridColor },
                beginAtZero: true,
                ticks: { color: tickColor, font: { size: 11 }, precision: 0 }
              },
              yMoney: {
                type: 'linear',
                display: true,
                position: 'right',
                border: { display: false },
                grid: { drawOnChartArea: false },
                beginAtZero: true,
                ticks: { color: tickColor, font: { size: 11 }, callback: v => '$' + v }
              }
            }
          }
        });
      };

      buildPerfChart(currentType);

      // Chart type buttons
      document.querySelectorAll('[data-perf-type]').forEach(btn => {
        btn.addEventListener('click', function() {
          document.querySelectorAll('[data-perf-type]').forEach(b => b.classList.remove('active'));
          this.classList.add('active');
          currentType = this.dataset.perfType;
          buildPerfChart(currentType);
        });
      });
    }

    // ── Hourly Traffic chart ──
    const hourlyCtx = document.getElementById('hourlyChart');
    if (hourlyCtx && window.chartData?.hourly) {
      const h2d = hourlyCtx.getContext('2d');
      const hGrad = h2d.createLinearGradient(0, 0, 0, 210);
      hGrad.addColorStop(0, '#2563eb');
      hGrad.addColorStop(1, '#60a5fa');
      new Chart(hourlyCtx, {
        type: 'bar',
        data: {
          labels: window.chartData.hourly.labels,
          datasets: [{
            label: 'Clicks',
            data: window.chartData.hourly.clicks,
            backgroundColor: hGrad,
            hoverBackgroundColor: '#1d4ed8',
            borderRadius: 6,
            borderSkipped: false,
            maxBarThickness: 18,
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { display: false },
            tooltip: tipOpts
          },
          scales: {
            x: { grid: { display: false }, border: { display: false }, ticks: { color: tickColor, font: { size: 10 }, maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } },
            y: { grid: { color: gridColor }, border: { display: false }, beginAtZero: true, min: 0, ticks: { color: tickColor, font: { size: 11 }, precision: 0 } }
          }
        }
      });
    }

    // ── Revenue/Traffic Chart (Analytics page — line/bar toggle) ──
    const revCtx = document.getElementById('revenueChart');
    if (revCtx && window.chartData?.revenue) {
      let revInstance = null;
      let revMetric = 'clicks';
      let revType = 'line';

      const revMetricCfg = {
        clicks:  { label: 'Clicks',  key: 'clicks',  color: '#7c3aed', isMoney: false },
        revenue: { label: 'Revenue', key: 'values',  color: '#10b981', isMoney: true  },
        fraud:   { label: 'Fraud',   key: 'fraud',   color: '#ef4444', isMoney: false },
      };

      const buildRevChart = (metric, type) => {
        if (revInstance) revInstance.destroy();
        const cfg = revMetricCfg[metric] || revMetricCfg.clicks;
        const raw = (window.chartData.revenue[cfg.key] || []).map(v => Number(v) || 0);
        const maxVal = Math.max(1, ...raw);
        const isBar = type === 'bar';
        const hex = cfg.color;

        revInstance = new Chart(revCtx, {
          type: type,
          data: {
            labels: window.chartData.revenue.labels || [],
            datasets: [{
              label: cfg.label,
              data: raw,
              borderColor: hex,
              backgroundColor: isBar ? hex + 'bb' : hex + '22',
              borderWidth: isBar ? 0 : 2,
              fill: !isBar,
              tension: 0.4,
              pointRadius: isBar ? 0 : 3,
              pointHoverRadius: 5,
              pointBackgroundColor: hex,
              borderRadius: isBar ? 4 : 0,
            }]
          },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
              legend: { display: false },
              tooltip: {
                backgroundColor: '#1a2035',
                borderColor: '#334155',
                borderWidth: 1,
                titleColor: '#f1f5f9',
                bodyColor: '#94a3b8',
                padding: 12,
                callbacks: {
                  label: (ctx) => cfg.isMoney
                    ? ' ' + cfg.label + ': $' + (ctx.parsed.y || 0).toFixed(2)
                    : ' ' + cfg.label + ': ' + (ctx.parsed.y || 0)
                }
              }
            },
            scales: {
              x: { grid: { color: 'rgba(100,116,139,0.12)' }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 12 } },
              y: {
                grid: { color: 'rgba(100,116,139,0.12)' },
                beginAtZero: true,
                min: 0,
                suggestedMax: maxVal * 1.2,
                ticks: { callback: v => cfg.isMoney ? '$' + v : v }
              }
            }
          }
        });
      };

      buildRevChart(revMetric, revType);

      // Metric buttons
      document.querySelectorAll('.rev-metric-btn').forEach(btn => {
        btn.addEventListener('click', function() {
          document.querySelectorAll('.rev-metric-btn').forEach(b => b.classList.remove('active'));
          this.classList.add('active');
          revMetric = this.dataset.revMetric;
          buildRevChart(revMetric, revType);
        });
      });

      // Chart type buttons (line / bar)
      document.querySelectorAll('.rev-type-btn').forEach(btn => {
        btn.addEventListener('click', function() {
          document.querySelectorAll('.rev-type-btn').forEach(b => b.classList.remove('active'));
          this.classList.add('active');
          revType = this.dataset.revType;
          buildRevChart(revMetric, revType);
        });
      });
    }

    // Geo chart
    const geoCtx = document.getElementById('geoChart');
    if (geoCtx && window.chartData?.geo) {
      new Chart(geoCtx, {
        type: 'doughnut',
        data: {
          labels: window.chartData.geo.labels,
          datasets: [{
            data: window.chartData.geo.values,
            backgroundColor: ['#7c3aed','#06b6d4','#10b981','#f59e0b','#ef4444','#ec4899','#f97316'],
            borderWidth: 2,
            borderColor: '#1a2035',
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { position: 'right', labels: { padding: 12, usePointStyle: true } },
            tooltip: { backgroundColor: '#1a2035', borderColor: '#1e2a3a', borderWidth: 1 }
          },
          cutout: '65%',
        }
      });
    }

    // Device chart
    const deviceCtx = document.getElementById('deviceChart');
    if (deviceCtx && window.chartData?.devices) {
      new Chart(deviceCtx, {
        type: 'bar',
        data: {
          labels: window.chartData.devices.labels,
          datasets: [{
            label: 'Clicks',
            data: window.chartData.devices.values,
            backgroundColor: ['#2563eb', '#06b6d4', '#10b981', '#7c3aed', '#f59e0b'],
            borderRadius: 8,
            borderSkipped: false,
            maxBarThickness: 44,
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: { legend: { display: false }, tooltip: tipOpts },
          scales: {
            x: { grid: { display: false }, border: { display: false }, ticks: { color: tickColor, font: { size: 12, weight: '600' } } },
            y: { grid: { color: gridColor }, border: { display: false }, beginAtZero: true, ticks: { color: tickColor, font: { size: 11 }, precision: 0 } }
          }
        }
      });
    }

    // Conversions by status
    const statusCtx = document.getElementById('statusChart');
    if (statusCtx && window.chartData?.conversions) {
      const ap = Number(window.chartData.conversions.approved) || 0;
      const pe = Number(window.chartData.conversions.pending)  || 0;
      const re = Number(window.chartData.conversions.rejected) || 0;
      const hasAny = (ap + pe + re) > 0;
      new Chart(statusCtx, {
        type: 'doughnut',
        data: {
          labels: ['Approved', 'Pending', 'Rejected'],
          datasets: [{
            data: hasAny ? [ap, pe, re] : [1, 0, 0],
            backgroundColor: hasAny ? ['#10b981', '#f59e0b', '#ef4444'] : [gridColor, gridColor, gridColor],
            borderWidth: 3,
            borderColor: cardBg,
            hoverOffset: 4,
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { display: false },
            tooltip: { ...tipOpts, enabled: hasAny }
          },
          cutout: '74%',
        }
      });
    }
  },

  // ── DataTables ──
  initDataTables() {
    document.querySelectorAll('table.data-table[data-searchable]').forEach(table => {
      const search = table.closest('.card')?.querySelector('[data-table-search]');
      if (!search) return;

      search.addEventListener('input', () => {
        const q = search.value.toLowerCase();
        table.querySelectorAll('tbody tr').forEach(row => {
          row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
        });
      });
    });

    // Sort columns
    document.querySelectorAll('th[data-sort]').forEach(th => {
      th.style.cursor = 'pointer';
      th.addEventListener('click', () => {
        const col = th.dataset.sort;
        const table = th.closest('table');
        const asc = th.dataset.sortDir !== 'asc';
        th.dataset.sortDir = asc ? 'asc' : 'desc';

        const rows = Array.from(table.querySelectorAll('tbody tr'));
        const idx = Array.from(th.parentElement.children).indexOf(th);

        rows.sort((a, b) => {
          const aVal = a.cells[idx]?.textContent.trim() || '';
          const bVal = b.cells[idx]?.textContent.trim() || '';
          const cmp = isNaN(aVal) ? aVal.localeCompare(bVal) : Number(aVal) - Number(bVal);
          return asc ? cmp : -cmp;
        });

        table.querySelector('tbody').append(...rows);
      });
    });
  },

  // ── Live Chat Widget ──
  initChat() {
    const sendBtn  = document.getElementById('chatSendBtn');
    const input    = document.getElementById('chatInput');
    const toggle   = document.getElementById('chatToggle');
    const closeBtn = document.getElementById('chatCloseBtn');
    const window_  = document.getElementById('chatWindow');
    if (!toggle || !window_) return; // no widget on this page

    this._chatLastId = 0;
    this._chatPoll   = null;

    // Toggle window open/close
    toggle.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      const isOpen = window_.classList.toggle('open');
      if (isOpen) {
        this._chatLoadMessages();
        this._chatPoll = setInterval(() => this._chatLoadMessages(), 4000);
      } else {
        clearInterval(this._chatPoll);
      }
    });

    closeBtn?.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      window_.classList.remove('open');
      clearInterval(this._chatPoll);
    });

    const doSend = () => this._chatSendMessage();
    sendBtn?.addEventListener('click', doSend);
    input?.addEventListener('keypress', e => {
      if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); doSend(); }
    });
  },

  _chatLoadMessages() {
    const container = document.getElementById('chatMessages');
    if (!container) return;
    fetch('/api/chat/messages?since=' + (this._chatLastId || 0))
      .then(r => r.json())
      .then(msgs => {
        if (!Array.isArray(msgs) || !msgs.length) return;
        msgs.forEach(m => {
          if (document.getElementById('cm' + m.id)) return;
          const isMine = +m.sender_id === +window.currentUserId;
          const div = document.createElement('div');
          div.id = 'cm' + m.id;
          div.className = 'chat-msg ' + (isMine ? 'sent' : 'recv');
          div.innerHTML = '<div>' + this.escapeHtml(m.message) + '</div><div class="chat-msg-time">' + (m.created_at || '').substr(11, 5) + '</div>';
          container.appendChild(div);
          this._chatLastId = Math.max(this._chatLastId || 0, +m.id);
        });
        container.scrollTop = container.scrollHeight;
      })
      .catch(() => {});
  },

  _chatSendMessage() {
    const input = document.getElementById('chatInput');
    const msg = input?.value?.trim();
    if (!msg) return;
    input.value = '';
    const fd = new FormData();
    fd.append('message', msg);
    fetch('/api/chat/send', { method: 'POST', body: fd })
      .then(() => this._chatLoadMessages())
      .catch(() => {});
  },

  // ── Notifications ──
  initNotifications() {
    // Notification bell
    const notifBtn = document.getElementById('notifBtn');
    const dropdown = document.getElementById('notifDropdown');
    if (notifBtn && dropdown) {
      notifBtn.addEventListener('click', e => {
        e.stopPropagation();
        dropdown.classList.toggle('open');
      });
    }

    // Theme toggle (dark ↔ light)
    const themeBtn = document.getElementById('themeToggle');
    if (themeBtn) {
      themeBtn.addEventListener('click', () => this.toggleTheme());
    }
  },

  // ── Toast Notifications ──
  initToasts() {
    // Auto dismiss existing toasts
    document.querySelectorAll('.toast').forEach(toast => {
      setTimeout(() => {
        toast.style.opacity = '0';
        setTimeout(() => toast.remove(), 300);
      }, 5000);
    });
  },

  showToast(message, type = 'info') {
    let container = document.getElementById('toastContainer');
    if (!container) {
      container = document.createElement('div');
      container.id = 'toastContainer';
      container.style.cssText = 'position:fixed;top:20px;right:20px;z-index:9999;display:flex;flex-direction:column;gap:8px;';
      document.body.appendChild(container);
    }

    const colors = { info: '#06b6d4', success: '#10b981', warning: '#f59e0b', danger: '#ef4444' };
    const toast = document.createElement('div');
    toast.className = 'toast';
    toast.style.cssText = `background:var(--bg-secondary);border:1px solid ${colors[type]}33;border-left:3px solid ${colors[type]};padding:12px 16px;border-radius:8px;font-size:13px;color:var(--text-primary);max-width:320px;box-shadow:var(--shadow);animation:slideDown .3s ease;`;
    toast.textContent = message;
    container.appendChild(toast);

    setTimeout(() => {
      toast.style.opacity = '0';
      toast.style.transition = '.3s';
      setTimeout(() => toast.remove(), 300);
    }, 4000);
  },

  escapeHtml(str) {
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
  },

  // ── Theme Toggle ──
  applyTheme(theme) {
    document.documentElement.setAttribute('data-theme', theme);
    document.body.classList.remove('theme-dark', 'theme-light');
    document.body.classList.add('theme-' + theme);

    const darkIcon  = document.getElementById('themeIconDark');
    const lightIcon = document.getElementById('themeIconLight');
    if (darkIcon)  darkIcon.style.display = theme === 'dark'  ? '' : 'none';
    if (lightIcon) lightIcon.style.display = theme === 'light' ? '' : 'none';

    // Dashboard sidebar logo: white in dark mode, original in light mode
    const sidebarLogo = document.querySelector('.sidebar-header img');
    if (sidebarLogo) {
      sidebarLogo.style.filter = theme === 'dark' ? 'brightness(0) invert(1)' : '';
    }

    // Login / register page logo: white in dark mode, original in light mode
    const loginLogo = document.querySelector('.login-logo img');
    if (loginLogo) {
      loginLogo.style.filter = theme === 'dark' ? 'brightness(0) invert(1)' : '';
    }

    // Landing page logos (nav + footer): white in dark mode, original in light mode
    document.querySelectorAll('.landing-logo-img').forEach(img => {
      img.style.filter = theme === 'dark' ? 'brightness(0) invert(1)' : '';
    });
  },

  setThemeCookie(theme) {
    // 1-year cookie readable by PHP on every request — no server round-trip needed
    const exp = new Date(Date.now() + 365 * 24 * 3600 * 1000).toUTCString();
    document.cookie = 'pref_theme=' + theme + '; path=/; expires=' + exp + '; SameSite=Lax';
    try {
      localStorage.setItem('pref-theme', theme);  // triggers storage event in other tabs
    } catch(e) {}
  },

  toggleTheme() {
    const current = document.documentElement.getAttribute('data-theme') || 'dark';
    const next = current === 'dark' ? 'light' : 'dark';
    this.applyTheme(next);
    this.setThemeCookie(next);

    // Also persist to DB (best-effort)
    fetch('/api/set-theme', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'theme=' + next,
    }).catch(() => {});
  },
};

// ── AJAX Helpers ──
async function apiCall(endpoint, method = 'GET', data = null) {
  const opts = {
    method,
    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  };
  if (data && method !== 'GET') opts.body = JSON.stringify(data);

  const res = await fetch(endpoint, opts);
  return res.json();
}

// ── Conversion actions ──
function submitConversionAction(action, id) {
  const csrf = document.querySelector('input[name="csrf"]')?.value || window.csrfToken || '';
  const fd = new FormData();
  fd.append('csrf', csrf);
  fd.append('action', action);
  fd.append('id', String(id));
  return fetch('/admin/conversions', { method: 'POST', body: fd })
    .then(() => location.reload());
}

function approveConversion(id) {
  if (!confirm('Approve this conversion?')) return;
  submitConversionAction('approve', id);
}

function rejectConversion(id) {
  if (!confirm('Reject this conversion?')) return;
  submitConversionAction('reject', id);
}

// ── Date Range Picker (simple) ──
function initDatePicker() {
  document.querySelectorAll('[data-date-range]').forEach(el => {
    el.addEventListener('change', () => el.closest('form')?.submit());
  });
}

// ── Smartlink copy ──
function copyTrackingLink(id) {
  const input = document.getElementById('link_' + id);
  if (input) {
    navigator.clipboard.writeText(input.value).then(() => App.showToast('Link copied to clipboard!', 'success'));
  }
}

// ── Initialize on DOM ready ──
document.addEventListener('DOMContentLoaded', () => {
  App.init();
  initDatePicker();

  // Real-time clock in header
  const clock = document.getElementById('liveClock');
  if (clock) {
    setInterval(() => {
      clock.textContent = new Date().toLocaleTimeString();
    }, 1000);
  }

  // Auto-hide alerts
  document.querySelectorAll('.alert[data-auto-hide]').forEach(alert => {
    setTimeout(() => {
      alert.style.transition = '.5s';
      alert.style.opacity = '0';
      setTimeout(() => alert.remove(), 500);
    }, 4000);
  });
});
