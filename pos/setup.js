'use strict';

const Setup = (() => {
  let serverUrl = '';
  let terminalCode = '';
  let licenceKey = '';
  let deferredInstall = null;

  function log(cls, msg) {
    const box = document.getElementById('setupLog');
    const first = box.querySelector('.info');
    if (first && first.textContent === 'Ready to begin setup...') first.remove();
    const div = document.createElement('div');
    div.className = 'log-line ' + cls;
    div.textContent = '[' + new Date().toLocaleTimeString() + '] ' + msg;
    box.prepend(div);
  }

  function showStep(n) {
    for (let i = 1; i <= 6; i++) {
      const el = document.getElementById('step' + i);
      if (el && i === n) el.classList.remove('hidden');
    }
  }

  function result(id, html) {
    document.getElementById(id).innerHTML = html;
  }

  function esc(s) {
    const d = document.createElement('div');
    d.textContent = s;
    return d.innerHTML;
  }

  async function api(endpoint, body) {
    const url = serverUrl.replace(/\/+$/, '') + endpoint;
    const res = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    });
    return res.json();
  }

  /* Step 1: Test server connection */
  async function testConnection() {
    serverUrl = document.getElementById('serverUrl').value.trim();
    if (!serverUrl) { result('step1Result', '<span style="color:var(--danger)">Enter a server URL.</span>'); return; }

    result('step1Result', '<div class="spinner"></div>');
    log('info', 'Testing connection to ' + serverUrl + '...');

    try {
      const r = await fetch(serverUrl.replace(/\/+$/, '') + '/api/pos-heartbeat.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ terminal_code: '__ping__' })
      });
      const data = await r.json();
      if (data && typeof data.ok !== 'undefined') {
        result('step1Result', '<span style="color:var(--success)">Server reachable. POS API is active.</span>');
        log('ok', 'Server connected successfully.');
        showStep(2);
      } else {
        result('step1Result', '<span style="color:var(--danger)">Server responded but POS API not found.</span>');
        log('err', 'POS API not available on this server.');
      }
    } catch (e) {
      result('step1Result', '<span style="color:var(--danger)">Cannot reach server: ' + esc(e.message) + '</span>');
      log('err', 'Connection failed: ' + e.message);
    }
  }

  /* Step 2: Register terminal */
  async function registerTerminal() {
    terminalCode = document.getElementById('termCode').value.trim().toUpperCase();
    const name = document.getElementById('termName').value.trim();
    const location = document.getElementById('termLocation').value.trim();
    const user = document.getElementById('adminUser').value.trim();
    const pass = document.getElementById('adminPass').value;

    if (!terminalCode || !name) {
      result('step2Result', '<span style="color:var(--danger)">Code and name are required.</span>');
      return;
    }

    result('step2Result', '<div class="spinner"></div>');
    log('info', 'Registering terminal ' + terminalCode + '...');

    try {
      const r = await api('/api/pos-register.php', {
        terminal_code: terminalCode,
        terminal_name: name,
        location: location,
        admin_user: user,
        admin_pass: pass
      });
      if (r.ok) {
        result('step2Result', '<span style="color:var(--success)">Terminal registered! ID: ' + r.terminal_id + '</span>');
        log('ok', 'Terminal ' + terminalCode + ' registered (id=' + r.terminal_id + ').');
        saveLocal({ terminal_code: terminalCode, terminal_name: name, terminal_id: r.terminal_id });
        showStep(3);
      } else {
        result('step2Result', '<span style="color:var(--danger)">' + esc(r.message || 'Registration failed.') + '</span>');
        log('err', 'Registration failed: ' + (r.message || 'unknown error'));
      }
    } catch (e) {
      result('step2Result', '<span style="color:var(--danger)">Network error: ' + esc(e.message) + '</span>');
      log('err', 'Network error during registration: ' + e.message);
    }
  }

  /* Step 3: Install licence */
  async function installLicence() {
    licenceKey = document.getElementById('licenceKey').value.trim();
    if (!licenceKey) {
      result('step3Result', '<span style="color:var(--danger)">Enter a licence key.</span>');
      return;
    }

    result('step3Result', '<div class="spinner"></div>');
    log('info', 'Installing licence on ' + terminalCode + '...');

    try {
      const r = await api('/api/pos-licence.php', {
        action: 'install',
        terminal_code: terminalCode,
        licence_key: licenceKey
      });
      if (r.ok) {
        result('step3Result', '<span style="color:var(--success)">Licence installed!</span>');
        log('ok', 'Licence installed successfully.');
        saveLocal({ licence_key: licenceKey });
        showStep(4);
        runDeviceChecks();
      } else {
        result('step3Result', '<span style="color:var(--danger)">' + esc(r.message || 'Licence install failed.') + '</span>');
        log('err', 'Licence install failed: ' + (r.message || 'unknown'));
      }
    } catch (e) {
      result('step3Result', '<span style="color:var(--danger)">Network error: ' + esc(e.message) + '</span>');
      log('err', 'Network error: ' + e.message);
    }
  }

  /* Step 4: Device checks */
  async function runDeviceChecks() {
    const checks = [
      { name: 'Service Worker', test: () => 'serviceWorker' in navigator },
      { name: 'LocalStorage', test: () => { try { localStorage.setItem('_t', '1'); localStorage.removeItem('_t'); return true; } catch { return false; } } },
      { name: 'Network Online', test: () => navigator.onLine },
      { name: 'HTTPS or localhost', test: () => location.protocol === 'https:' || location.hostname === 'localhost' || location.hostname === '127.0.0.1' },
      { name: 'Screen Size', test: () => screen.width >= 320 },
      { name: 'JSON Support', test: () => typeof JSON.parse === 'function' },
      { name: 'Fetch API', test: () => typeof fetch === 'function' },
      { name: 'PWA Installable', test: () => 'BeforeInstallPromptEvent' in window || deferredInstall !== null }
    ];

    const container = document.getElementById('deviceChecks');
    container.innerHTML = '';
    let allOk = true;

    for (const c of checks) {
      const ok = c.test();
      if (!ok) allOk = false;
      const div = document.createElement('div');
      div.className = 'step ' + (ok ? 'done' : 'error');
      div.innerHTML = '<h3>' + esc(c.name) + '</h3><p>' + (ok ? 'Passed' : 'Not available') + '</p>';
      container.appendChild(div);
      log(ok ? 'ok' : 'warn', 'Device check: ' + c.name + ' — ' + (ok ? 'OK' : 'Not available'));
    }

    if (allOk) {
      log('ok', 'All device checks passed.');
    } else {
      log('warn', 'Some device checks failed (non-critical features may be limited).');
    }

    showStep(5);
  }

  /* Step 5: Packaging check */
  async function runPackagingCheck() {
    const el = document.getElementById('pkgCheckResult');
    el.innerHTML = '<div class="spinner"></div>';
    log('info', 'Running packaging check on server...');

    try {
      const r = await api('/api/pos-packaging.php', { terminal_code: terminalCode });
      let html = '';
      if (r.ok) {
        html = '<div style="color:var(--success); font-weight:600; font-size:1.1rem;">All checks passed!</div>';
        log('ok', 'Packaging check passed.');
      } else {
        html = '<div style="color:var(--danger); font-weight:600;">Some checks failed:</div>';
        log('err', 'Packaging check failed.');
      }
      if (r.errors) r.errors.forEach(e => { html += '<p style="color:var(--danger);">&#10007; ' + esc(e) + '</p>'; log('err', '  ' + e); });
      if (r.warnings) r.warnings.forEach(w => { html += '<p style="color:var(--warn);">&#9888; ' + esc(w) + '</p>'; log('warn', '  ' + w); });
      el.innerHTML = html;

      showStep(6);
      document.getElementById('doneCode').textContent = terminalCode;

      saveLocal({
        server: serverUrl,
        heartbeat_interval: 30,
        setup_complete: true,
        setup_date: new Date().toISOString()
      });

      log('ok', 'Setup complete! Terminal ' + terminalCode + ' is ready.');
    } catch (e) {
      el.innerHTML = '<div style="color:var(--danger);">Network error: ' + esc(e.message) + '</div>';
      log('err', 'Packaging check network error: ' + e.message);
    }
  }

  /* ---- Local storage ------------------------------------------------- */

  function saveLocal(data) {
    let cfg = {};
    try { cfg = JSON.parse(localStorage.getItem('shg_pos_config') || '{}'); } catch { cfg = {}; }
    Object.assign(cfg, data);
    localStorage.setItem('shg_pos_config', JSON.stringify(cfg));
  }

  /* ---- PWA install --------------------------------------------------- */

  window.addEventListener('beforeinstallprompt', e => {
    e.preventDefault();
    deferredInstall = e;
    const btn = document.getElementById('installPwaBtn');
    if (btn) {
      btn.disabled = false;
      btn.onclick = async () => {
        deferredInstall.prompt();
        const result = await deferredInstall.userChoice;
        if (result.outcome === 'accepted') {
          btn.textContent = 'Installed!';
          log('ok', 'PWA installed on device.');
        }
        deferredInstall = null;
      };
    }
  });

  return {
    testConnection,
    registerTerminal,
    installLicence,
    runDeviceChecks,
    runPackagingCheck
  };
})();
