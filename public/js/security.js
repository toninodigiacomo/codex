/**
 * Authentification forte côté navigateur :
 *  - passkeys (WebAuthn) : connexion, second facteur, enregistrement ;
 *  - « Confirme que c'est bien toi » : quand une action sensible répond 403 « reauth_required », une fenêtre demande le
 *    mot de passe ou une passkey, puis la requête est rejouée automatiquement (fetch enveloppé, aucune autre page à changer) ;
 *  - dans « Mon compte » : liste des passkeys et des appareils de confiance (section ajoutée à l'ouverture de la fenêtre).
 * Chargé après i18n.js (t() doit exister).
 */
(function () {
  'use strict';

  const tr = (key, vars) => (window.t ? window.t(key, vars) : key);

  // ---------------------------------------------------------------- utilitaires

  function esc(s) {
    const d = document.createElement('div');
    d.textContent = s == null ? '' : String(s);
    return d.innerHTML;
  }

  function dec(s) {
    s = String(s).replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) s += '=';
    const bin = atob(s);
    const out = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out.buffer;
  }

  function enc(buf) {
    const u = new Uint8Array(buf);
    let s = '';
    for (let i = 0; i < u.length; i++) s += String.fromCharCode(u[i]);
    return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  function errText(code) {
    const key = 'sec.err.' + code;
    const txt = tr(key);
    return txt === key ? tr('sec.err.generic') : txt;
  }

  const origFetch = window.fetch.bind(window);

  /** Appel JSON simple vers l'API ; lève une Error dont le message est déjà traduit. */
  async function call(method, url, body) {
    const res = await window.fetch(url, {
      method,
      headers: body !== undefined ? { 'Content-Type': 'application/json' } : undefined,
      body: body !== undefined ? JSON.stringify(body) : undefined,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      const err = new Error(errText(data.code || data.error));
      err.code = data.code || data.error;
      throw err;
    }
    return data;
  }

  function passkeysSupported() {
    return !!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext);
  }

  // ---------------------------------------------------------------- WebAuthn

  function readOptions(o) {
    return {
      challenge: dec(o.challenge),
      rpId: o.rpId,
      timeout: o.timeout,
      userVerification: 'required',
      allowCredentials: (o.allowCredentials || []).map((c) => ({
        type: 'public-key',
        id: dec(c.id),
        transports: c.transports && c.transports.length ? c.transports : undefined,
      })),
    };
  }

  async function assertWith(options) {
    let cred;
    try {
      cred = await navigator.credentials.get({ publicKey: readOptions(options) });
    } catch (e) {
      const err = new Error(e && e.name === 'NotAllowedError' ? tr('sec.err.cancelled') : tr('sec.err.generic'));
      err.code = 'cancelled';
      throw err;
    }
    return {
      id: cred.id,
      rawId: enc(cred.rawId),
      type: cred.type,
      response: {
        clientDataJSON: enc(cred.response.clientDataJSON),
        authenticatorData: enc(cred.response.authenticatorData),
        signature: enc(cred.response.signature),
        userHandle: cred.response.userHandle ? enc(cred.response.userHandle) : null,
      },
    };
  }

  async function createWith(o) {
    const pk = {
      challenge: dec(o.challenge),
      rp: o.rp,
      user: { id: dec(o.user.id), name: o.user.name, displayName: o.user.displayName },
      pubKeyCredParams: o.pubKeyCredParams,
      timeout: o.timeout,
      attestation: 'none',
      authenticatorSelection: o.authenticatorSelection,
      excludeCredentials: (o.excludeCredentials || []).map((c) => ({ type: 'public-key', id: dec(c.id) })),
    };
    let cred;
    try {
      cred = await navigator.credentials.create({ publicKey: pk });
    } catch (e) {
      const err = new Error(e && e.name === 'InvalidStateError' ? tr('sec.err.already_registered') : tr('sec.err.cancelled'));
      err.code = 'cancelled';
      throw err;
    }
    return {
      id: cred.id,
      rawId: enc(cred.rawId),
      type: cred.type,
      response: {
        clientDataJSON: enc(cred.response.clientDataJSON),
        attestationObject: enc(cred.response.attestationObject),
        transports: cred.response.getTransports ? cred.response.getTransports() : [],
      },
    };
  }

  /** Premier écran : connexion par passkey seule (aucun mot de passe ni code). */
  async function passkeyLogin(remember) {
    const options = await call('POST', '/api/auth/passkey-options', {});
    const credential = await assertWith(options);
    return call('POST', '/api/auth/passkey-login', { credential, remember: !!remember });
  }

  /** Second écran : passkey à la place du code. */
  async function passkeyMfa() {
    const options = await call('POST', '/api/auth/mfa-passkey-options', {});
    const credential = await assertWith(options);
    return call('POST', '/api/auth/mfa-passkey', { credential });
  }

  async function passkeyRegister(label) {
    const options = await call('POST', '/api/auth/passkeys', {});
    const credential = await createWith(options);
    return call('POST', '/api/auth/passkeys', { label, credential });
  }

  window.CodexSecurity = { passkeysSupported, passkeyLogin, passkeyMfa, passkeyRegister };

  // ---------------------------------------------------------------- confirmation des actions sensibles

  let reauthPromise = null;

  function askReauth() {
    return new Promise((resolve) => {
      const backdrop = document.createElement('div');
      backdrop.className = 'dialog-backdrop';
      backdrop.style.zIndex = '300';
      backdrop.innerHTML = `
        <div class="dialog" role="dialog" aria-modal="true" aria-label="${esc(tr('sec.reauth_title'))}" style="max-width:420px;">
          <div class="dialog-title">${esc(tr('sec.reauth_title'))}</div>
          <p class="text-muted" style="font-size:13.5px;margin-top:0;">${esc(tr('sec.reauth_lead'))}</p>
          <div id="reauthPasskeyWrap" hidden style="margin-bottom:12px;">
            <button type="button" class="btn btn-primary btn-block" id="reauthPasskey">${esc(tr('sec.reauth_passkey'))}</button>
            <p class="text-muted" style="text-align:center;font-size:12px;margin:10px 0 0;">${esc(tr('login.or'))}</p>
          </div>
          <form id="reauthForm" style="display:flex;flex-direction:column;gap:10px;">
            <label for="reauthPassword" style="font-size:13px;">${esc(tr('login.password'))}</label>
            <input class="input" id="reauthPassword" type="password" autocomplete="current-password" required />
            <button type="submit" class="btn btn-secondary btn-block">${esc(tr('sec.reauth_confirm'))}</button>
          </form>
          <p class="account-error" id="reauthError" style="margin-top:10px;" hidden></p>
          <div class="dialog-actions"><button type="button" class="btn btn-ghost" id="reauthCancel">${esc(tr('common.cancel'))}</button></div>
        </div>`;
      document.body.appendChild(backdrop);
      const errEl = backdrop.querySelector('#reauthError');
      const done = (ok) => { backdrop.remove(); resolve(ok); };
      const fail = (e) => { errEl.textContent = e.message; errEl.hidden = false; };

      backdrop.querySelector('#reauthCancel').addEventListener('click', () => done(false));
      backdrop.querySelector('#reauthForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        errEl.hidden = true;
        try {
          await call('POST', '/api/auth/reauth', { password: backdrop.querySelector('#reauthPassword').value });
          done(true);
        } catch (err) { fail(err); }
      });
      backdrop.querySelector('#reauthPassword').focus();

      if (passkeysSupported()) {
        call('POST', '/api/auth/reauth-options', {}).then((r) => {
          if (!r.has_passkeys) return;
          backdrop.querySelector('#reauthPasskeyWrap').hidden = false;
          backdrop.querySelector('#reauthPasskey').addEventListener('click', async () => {
            errEl.hidden = true;
            try {
              const credential = await assertWith(r.options);
              await call('POST', '/api/auth/reauth', { credential });
              done(true);
            } catch (err) {
              fail(err);
              // le défi est à usage unique : on en demande un nouveau pour un nouvel essai
              call('POST', '/api/auth/reauth-options', {}).then((n) => { r.options = n.options; }).catch(() => {});
            }
          });
        }).catch(() => {});
      }
    });
  }

  function ensureReauth() {
    if (!reauthPromise) {
      reauthPromise = askReauth().finally(() => { reauthPromise = null; });
    }
    return reauthPromise;
  }

  // Toute réponse « reauth_required » ouvre la fenêtre (une seule, même si plusieurs appels échouent en même temps),
  // puis la requête d'origine est rejouée une fois.
  window.fetch = async function (input, init) {
    const res = await origFetch(input, init);
    if (res.status !== 403) return res;
    const url = typeof input === 'string' ? input : (input && input.url) || '';
    if (!/\/api\//.test(url) || /\/api\/auth\/(reauth|passkey-|mfa-)/.test(url)) return res;
    let data = null;
    try { data = await res.clone().json(); } catch (_) { /* pas du JSON */ }
    if (!data || data.code !== 'reauth_required') return res;
    const ok = await ensureReauth();
    return ok ? origFetch(input, init) : res;
  };

  // ---------------------------------------------------------------- « Mon compte » : passkeys et appareils

  function fmtDate(iso) {
    if (!iso) return tr('sec.never');
    return new Date(iso).toLocaleString(document.documentElement.lang || 'fr', { dateStyle: 'medium', timeStyle: 'short' });
  }

  async function renderSecurity(host) {
    host.innerHTML = `<p class="text-muted">${esc(tr('common.loading'))}</p>`;
    let pk;
    let dv;
    try {
      [pk, dv] = await Promise.all([call('GET', '/api/auth/passkeys'), call('GET', '/api/auth/devices')]);
    } catch (e) {
      host.innerHTML = `<p class="account-error">${esc(e.message)}</p>`;
      return;
    }
    const canAdd = passkeysSupported() && pk.usable && pk.passkeys.length < pk.max;
    host.innerHTML = `
      <h3>${esc(tr('sec.passkeys'))}</h3>
      <p class="text-muted" style="font-size:13px;margin-top:-4px;">${esc(tr('sec.passkeys_hint'))}</p>
      ${pk.passkeys.length ? `<ul class="sec-list">${pk.passkeys.map((p) => `
        <li><span><strong>${esc(p.label)}</strong><br><small class="text-muted">${esc(tr('sec.added'))} ${esc(fmtDate(p.created_at))} · ${esc(tr('sec.last_used'))} ${esc(fmtDate(p.last_used_at))}</small></span>
        <button type="button" class="btn btn-ghost btn-sm" data-del-passkey="${p.id}">${esc(tr('sec.remove'))}</button></li>`).join('')}</ul>`
        : `<p class="text-muted" style="font-size:13px;">${esc(tr('sec.no_passkey'))}</p>`}
      ${canAdd ? `
        <div class="sec-add">
          <input class="input" id="secPasskeyLabel" maxlength="100" placeholder="${esc(tr('sec.passkey_label_ph'))}" />
          <button type="button" class="btn btn-secondary" id="secAddPasskey">${esc(tr('sec.add_passkey'))}</button>
        </div>`
        : `<p class="text-muted" style="font-size:12.5px;">${esc(!pk.usable || !passkeysSupported() ? tr('sec.passkey_unavailable') : tr('sec.passkey_max'))}</p>`}
      <div id="secMsg"></div>
      <h3 style="margin-top:18px;">${esc(tr('sec.devices'))}</h3>
      <p class="text-muted" style="font-size:13px;margin-top:-4px;">${esc(tr('sec.devices_hint'))}</p>
      ${dv.devices.length ? `<ul class="sec-list">${dv.devices.map((d) => `
        <li><span><strong>${esc(d.label || '?')}</strong>${d.current ? ` <span class="sec-badge">${esc(tr('sec.this_device'))}</span>` : ''}<br>
          <small class="text-muted">${esc(tr('sec.last_used'))} ${esc(fmtDate(d.last_used_at))} · ${esc(tr('sec.expires'))} ${esc(fmtDate(d.expires_at))}</small></span>
        <button type="button" class="btn btn-ghost btn-sm" data-del-device="${d.id}">${esc(tr('sec.revoke'))}</button></li>`).join('')}</ul>
        <button type="button" class="btn btn-ghost btn-sm" id="secRevokeAll">${esc(tr('sec.revoke_all'))}</button>`
        : `<p class="text-muted" style="font-size:13px;">${esc(tr('sec.no_device'))}</p>`}`;

    const msg = host.querySelector('#secMsg');
    const show = (text, ok) => { msg.innerHTML = `<p class="${ok ? 'account-success' : 'account-error'}">${esc(text)}</p>`; };

    const addBtn = host.querySelector('#secAddPasskey');
    if (addBtn) {
      addBtn.addEventListener('click', async () => {
        const label = host.querySelector('#secPasskeyLabel').value.trim() || tr('sec.passkey_label_default');
        addBtn.disabled = true;
        try {
          await passkeyRegister(label);
          await renderSecurity(host);
          host.querySelector('#secMsg').innerHTML = `<p class="account-success">${esc(tr('sec.passkey_added'))}</p>`;
        } catch (e) {
          addBtn.disabled = false;
          show(e.message, false);
        }
      });
    }
    host.querySelectorAll('[data-del-passkey]').forEach((b) => b.addEventListener('click', async () => {
      if (!confirm(tr('sec.confirm_remove_passkey'))) return;
      try { await call('DELETE', '/api/auth/passkeys/' + b.dataset.delPasskey); await renderSecurity(host); } catch (e) { show(e.message, false); }
    }));
    host.querySelectorAll('[data-del-device]').forEach((b) => b.addEventListener('click', async () => {
      try { await call('DELETE', '/api/auth/devices/' + b.dataset.delDevice); await renderSecurity(host); } catch (e) { show(e.message, false); }
    }));
    const all = host.querySelector('#secRevokeAll');
    if (all) {
      all.addEventListener('click', async () => {
        if (!confirm(tr('sec.confirm_revoke_all'))) return;
        try { await call('DELETE', '/api/auth/devices'); await renderSecurity(host); } catch (e) { show(e.message, false); }
      });
    }
  }

  // La fenêtre « Mon compte » est construite à chaque ouverture par account.js : on y ajoute notre section avant « Déconnexion ».
  new MutationObserver((mutations) => {
    for (const m of mutations) {
      for (const node of m.addedNodes) {
        if (!(node instanceof HTMLElement)) continue;
        const dialog = node.matches('.account-dialog') ? node : node.querySelector('.account-dialog');
        if (!dialog || dialog.querySelector('#accountSecuritySection')) continue;
        const section = document.createElement('div');
        section.className = 'account-section';
        section.id = 'accountSecuritySection';
        const logout = dialog.querySelector('a[href="logout.php"]');
        const anchor = logout ? logout.closest('.account-section') : null;
        if (anchor) anchor.parentNode.insertBefore(section, anchor); else dialog.appendChild(section);
        renderSecurity(section);
      }
    }
  }).observe(document.documentElement, { childList: true, subtree: true });

  const style = document.createElement('style');
  style.textContent = `
    .sec-list { list-style: none; margin: 8px 0 10px; padding: 0; display: flex; flex-direction: column; gap: 8px; }
    .sec-list li { display: flex; justify-content: space-between; align-items: center; gap: 10px; font-size: 13.5px; }
    .sec-add { display: flex; gap: 8px; margin: 8px 0; }
    .sec-add .input { flex: 1; }
    .sec-badge { font-size: 11px; font-weight: 700; padding: 1px 7px; border-radius: 99px; background: var(--color-accent); color: #fff; vertical-align: middle; }`;
  document.head.appendChild(style);
})();
