'use strict';

const POS = (() => {
  const APP_VERSION = '1.0.0';
  let config = {};
  let heartbeatTimer = null;
  let deferredInstallPrompt = null;

  /* ---- Config (localStorage) ---------------------------------------- */

  function loadConfig() {
    try {
      config = JSON.parse(localStorage.getItem('shg_pos_config') || '{}');
    } catch { config = {}; }
    return config;
  }

  function saveConfig(c) {
    config = { ...config, ...c };
    localStorage.setItem('shg_pos_config', JSON.stringify(config));
  }

  function isConfigured() {
    return !!(config.server && config.terminal_code && config.licence_key);
  }

  /* ---- API calls ----------------------------------------------------- */

  async function api(endpoint, body) {
    const url = (config.server || '').replace(/\/+$/, '') + endpoint;
    const opts = {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    };
    const res = await fetch(url, opts);
    return res.json();
  }

  /* ---- Heartbeat ----------------------------------------------------- */

  async function sendHeartbeat() {
    if (!isConfigured()) return;
    const body = {
      terminal_code: config.terminal_code,
      app_version: APP_VERSION,
      meta: {
        platform: navigator.platform,
        ua: navigator.userAgent.substring(0, 150),
        screen: screen.width + 'x' + screen.height,
        online: navigator.onLine
      }
    };
    try {
      const r = await api('/api/pos-heartbeat.php', body);
      const now = new Date().toLocaleTimeString();
      if (r.ok) {
        logHb('ok', now + ' — Heartbeat OK (next: ' + r.next_ping + 's)');
        updateStatus('online');
        if (r.next_ping && heartbeatTimer) {
          clearInterval(heartbeatTimer);
          heartbeatTimer = setInterval(sendHeartbeat, r.next_ping * 1000);
        }
      } else {
        logHb('err', now + ' — ' + (r.message || 'Failed'));
      }
      refreshDashboard(r);
      return r;
    } catch (e) {
      logHb('err', new Date().toLocaleTimeString() + ' — Network error: ' + e.message);
      updateStatus('offline');
    }
  }

  function toggleAutoHeartbeat() {
    if (heartbeatTimer) {
      clearInterval(heartbeatTimer);
      heartbeatTimer = null;
      document.getElementById('hbAuto').textContent = 'OFF';
      document.getElementById('toggleAutoHb').textContent = 'Start Auto';
    } else {
      const interval = (config.heartbeat_interval || 30) * 1000;
      heartbeatTimer = setInterval(sendHeartbeat, interval);
      document.getElementById('hbAuto').textContent = 'ON';
      document.getElementById('toggleAutoHb').textContent = 'Stop Auto';
      sendHeartbeat();
    }
  }

  function logHb(cls, msg) {
    const box = document.getElementById('hbLog');
    if (box.querySelector('.info')) box.innerHTML = '';
    const div = document.createElement('div');
    div.className = 'log-line ' + cls;
    div.textContent = msg;
    box.prepend(div);
    document.getElementById('hbLast').textContent = new Date().toLocaleTimeString();
  }

  /* ---- Packaging check ----------------------------------------------- */

  async function runPackagingCheck() {
    if (!isConfigured()) return;
    const el = document.getElementById('pkgResult');
    el.innerHTML = '<div class="spinner"></div>';
    try {
      const r = await api('/api/pos-packaging.php', {
        terminal_code: config.terminal_code
      });
      let html = '';
      if (r.ok) {
        html = '<div style="color:var(--success); font-weight:600;">All checks passed.</div>';
      } else {
        html = '<div style="color:var(--danger); font-weight:600;">Check failed:</div>';
      }
      if (r.errors && r.errors.length) {
        html += '<ul style="margin-top:8px;">';
        r.errors.forEach(e => { html += '<li style="color:var(--danger);">' + esc(e) + '</li>'; });
        html += '</ul>';
      }
      if (r.warnings && r.warnings.length) {
        html += '<ul style="margin-top:8px;">';
        r.warnings.forEach(w => { html += '<li style="color:var(--warn);">' + esc(w) + '</li>'; });
        html += '</ul>';
      }
      el.innerHTML = html;
      document.getElementById('statPackaging').textContent = r.ok ? 'OK' : 'FAIL';
    } catch (e) {
      el.innerHTML = '<div style="color:var(--danger);">Network error: ' + esc(e.message) + '</div>';
    }
  }

  /* ---- Dashboard refresh --------------------------------------------- */

  function refreshDashboard(hbResult) {
    if (hbResult && hbResult.ok) {
      document.getElementById('statOnline').textContent = 'YES';
      document.getElementById('statOnline').style.color = 'var(--success)';
      document.getElementById('statLicence').textContent = hbResult.licensed ? 'Active' : 'None';
      document.getElementById('statLicence').style.color = hbResult.licensed ? 'var(--success)' : 'var(--danger)';
      document.getElementById('hbInterval').textContent = hbResult.next_ping || '—';
      document.getElementById('licStatus').textContent = hbResult.licensed ? 'Active' : 'None';
      document.getElementById('licStatus').style.color = hbResult.licensed ? 'var(--success)' : 'var(--danger)';
    }
    document.getElementById('statHeartbeat').textContent = new Date().toLocaleTimeString();
  }

  async function refreshStatus() {
    await sendHeartbeat();
  }

  /* ---- UI helpers ---------------------------------------------------- */

  function esc(s) {
    const d = document.createElement('div');
    d.textContent = s;
    return d.innerHTML;
  }

  function updateStatus(state) {
    const b = document.getElementById('statusBadge');
    b.className = 'status-badge ' + state;
    const dot = b.querySelector('.dot');
    if (state === 'online') {
      dot.classList.add('pulse');
      b.lastChild.textContent = ' Online';
    } else if (state === 'offline') {
      dot.classList.remove('pulse');
      b.lastChild.textContent = ' Offline';
    } else {
      dot.classList.remove('pulse');
      b.lastChild.textContent = ' ' + state;
    }
  }

  function switchTab(name) {
    document.querySelectorAll('.tab').forEach(t => t.classList.toggle('active', t.dataset.tab === name));
    ['dashboard', 'heartbeat', 'packaging', 'settings'].forEach(id => {
      const el = document.getElementById('tab-' + id);
      if (el) el.classList.toggle('hidden', id !== name);
    });
  }

  /* ---- Settings ------------------------------------------------------ */

  function populateSettings() {
    document.getElementById('cfgServer').value = config.server || '';
    document.getElementById('cfgCode').value = config.terminal_code || '';
    document.getElementById('cfgLicence').value = config.licence_key || '';
    document.getElementById('appPwa').textContent =
      ('serviceWorker' in navigator) ? 'Supported' : 'Not supported';
    document.getElementById('appDevice').textContent =
      (screen.width + 'x' + screen.height);
    document.getElementById('appPlatform').textContent = navigator.platform;
  }

  function saveSettings() {
    const server = document.getElementById('cfgServer').value.trim();
    if (server) saveConfig({ server });
    alert('Settings saved.');
  }

  function resetTerminal() {
    if (!confirm('Reset this terminal? All local config will be cleared.')) return;
    localStorage.removeItem('shg_pos_config');
    location.reload();
  }

  /* ---- PWA install --------------------------------------------------- */

  window.addEventListener('beforeinstallprompt', e => {
    e.preventDefault();
    deferredInstallPrompt = e;
    const btn = document.getElementById('installBtn');
    if (btn) {
      btn.disabled = false;
      btn.onclick = async () => {
        deferredInstallPrompt.prompt();
        const result = await deferredInstallPrompt.userChoice;
        if (result.outcome === 'accepted') btn.textContent = 'Installed!';
        deferredInstallPrompt = null;
      };
    }
  });

  /* ---- Boot ---------------------------------------------------------- */

  function init() {
    loadConfig();

    // Register service worker
    if ('serviceWorker' in navigator) {
      navigator.serviceWorker.register('sw.js').catch(() => {});
    }

    // Tab switching
    document.querySelectorAll('.tab').forEach(t => {
      t.addEventListener('click', () => switchTab(t.dataset.tab));
    });

    if (!isConfigured()) {
      document.getElementById('setupNeeded').classList.remove('hidden');
      updateStatus('setup');
      return;
    }

    // Show main app
    document.getElementById('mainApp').classList.remove('hidden');
    document.getElementById('termCode').textContent = config.terminal_code;
    document.getElementById('termName').textContent = config.terminal_name || '';
    populateSettings();

    // Start heartbeat
    sendHeartbeat();
    const interval = (config.heartbeat_interval || 30) * 1000;
    heartbeatTimer = setInterval(sendHeartbeat, interval);
    document.getElementById('hbAuto').textContent = 'ON';
    document.getElementById('toggleAutoHb').textContent = 'Stop Auto';
  }

  document.addEventListener('DOMContentLoaded', init);

  return {
    sendHeartbeat,
    toggleAutoHeartbeat,
    runPackagingCheck,
    refreshStatus,
    saveSettings,
    resetTerminal
  };
})();
