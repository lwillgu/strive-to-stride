function replaceContent(...children) { $('content').replaceChildren(...children.flat(Infinity).filter(child => child != null && child !== false)); }
const $ = id => document.getElementById(id);
const DEMO_MODE = document.body.dataset.demo === 'true';
const DEMO_LAYOUT_KEY = 'sts-demo-layout';

function readDemoLayout() {
  if (!DEMO_MODE) return {};
  try {
    const value = JSON.parse(localStorage.getItem(DEMO_LAYOUT_KEY) || '{}');
    return {
      day: value.day === 'list' || value.day === 'modules' ? value.day : null,
      plan: value.plan === 'list' || value.plan === 'modules' ? value.plan : null,
      dayModuleLayouts: value.dayModuleLayouts && typeof value.dayModuleLayouts === 'object' ? value.dayModuleLayouts : {},
      planModuleLayouts: value.planModuleLayouts && typeof value.planModuleLayouts === 'object' ? value.planModuleLayouts : {},
    };
  } catch { return {}; }
}

function saveLayoutPreference(scope, layout) {
  if (!DEMO_MODE) {
    const action = scope === 'day' ? 'day_layout_save' : 'plan_layout_save';
    const label = scope === 'day' ? 'Day' : 'Plan';
    const key = scope === 'day' ? 'dayLayout' : 'planLayout';
    const column = scope === 'day' ? 'day_layout' : 'plan_layout';
    const previous = S[key];
    if (previous === layout) return;
    S[key] = layout;
    patchCachedPreference(column, layout);
    render();
    const revision = ++layoutPreferenceRevisions[scope];
    post({ action, layout }).then(() => toast(`${label} view saved`)).catch(error => {
      if (revision === layoutPreferenceRevisions[scope]) {
        S[key] = previous;
        patchCachedPreference(column, previous);
        render();
      }
      toast(error.message || `${label} view could not be saved`);
    });
    return;
  }
  const key = scope === 'day' ? 'dayLayout' : 'planLayout';
  S[key] = layout === 'list' ? 'list' : 'modules';
  try {
    const current = readDemoLayout();
    current[scope] = S[key];
    localStorage.setItem(DEMO_LAYOUT_KEY, JSON.stringify(current));
  } catch { /* layout remains active until reload */ }
  render();
}

function saveModuleLayoutsPreference(scope, layouts) {
  const key = scope === 'day' ? 'dayModuleLayouts' : 'planModuleLayouts';
  const previous = S[key];
  S[key] = layouts;
  if (!DEMO_MODE) {
    const column = scope === 'day' ? 'day_module_layouts' : 'plan_module_layouts';
    patchCachedPreference(column, layouts);
    const revision = ++moduleLayoutRevisions[scope];
    post({ action: 'module_layouts_save', tab: scope, layouts }).then(() => {
      if (revision === moduleLayoutRevisions[scope]) toast(`${scope === 'day' ? 'Day' : 'Plan'} module layouts saved`);
    }).catch(error => {
      if (revision === moduleLayoutRevisions[scope]) {
        S[key] = previous;
        patchCachedPreference(column, previous);
        render();
      }
      toast(error.message || 'Module display could not be saved');
    });
    return;
  }
  try {
    const current = readDemoLayout();
    current[key] = layouts;
    localStorage.setItem(DEMO_LAYOUT_KEY, JSON.stringify(current));
  } catch { /* layout remains active until reload */ }
  render();
}

const layoutPreferenceRevisions = { day: 0, plan: 0 };
const moduleLayoutRevisions = { day: 0, plan: 0 };
function patchCachedPreference(column, value) {
  if (accountSettings) accountSettings[column] = value;
  for (const [key, text] of viewCache) {
    const data = JSON.parse(text);
    if (key !== JSON.stringify({ view: 'settings' }) && !Object.prototype.hasOwnProperty.call(data, column)) continue;
    data[column] = value;
    viewCache.set(key, JSON.stringify(data));
  }
}

function moduleLayout(scope, key, moduleSettings = null) {
  const layouts = scope === 'day' ? S.dayModuleLayouts : S.planModuleLayouts;
  if (layouts?.[key] === 'list' || layouts?.[key] === 'modules') return layouts[key];
  return moduleSettings?.[scope === 'day' ? 'layout_day' : 'layout_plan'] === 'list' ? 'list' : 'modules';
}
function applyModuleDisplaySettings(settings) {
  if (!settings || DEMO_MODE) return;
  if (Array.isArray(settings.day_module_order)) S.dayModuleOrder = settings.day_module_order.slice();
  if (Array.isArray(settings.plan_module_order)) S.planModuleOrder = settings.plan_module_order.slice();
  if (settings.day_module_layouts && typeof settings.day_module_layouts === 'object') S.dayModuleLayouts = settings.day_module_layouts;
  if (settings.plan_module_layouts && typeof settings.plan_module_layouts === 'object') S.planModuleLayouts = settings.plan_module_layouts;
}

// Tiny DOM helper. Text always goes in via textContent, never innerHTML.
function el(tag, props = {}, ...kids) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) {
    if (v == null || v === false) continue;
    if (k === 'class') n.className = v;
    else if (k === 'text') n.textContent = v;
    else if (k === 'value' || k === 'checked') n[k] = v;
    else if (k.startsWith('on')) n.addEventListener(k.slice(2), v);
    else n.setAttribute(k, v === true ? '' : v);
  }
  for (const kid of kids.flat(Infinity)) if (kid != null && kid !== false) n.append(kid);
  return n;
}

let inlinePanelId = 0;
// Small accessible disclosure for optional forms and data, without <details> styling.
function inlinePanel(label, children, { className = '', buttonClass = 'link', closeLabel = 'Hide ' + label.toLowerCase() } = {}) {
  const id = `inline-panel-${++inlinePanelId}`;
  const content = el('div', { class: 'inline-panel-body', id, hidden: true }, children);
  const button = el('button', { type: 'button', class: `inline-panel-trigger ${buttonClass}`,
    text: label, 'aria-controls': id, 'aria-expanded': 'false', onclick: () => {
      content.hidden = !content.hidden;
      button.setAttribute('aria-expanded', String(!content.hidden));
      button.textContent = content.hidden ? label : closeLabel;
    } });
  return el('div', { class: `inline-panel ${className}` }, button, content);
}

function askSecret(title, message, options = {}) {
  return new Promise(resolve => {
    const dialog = el('dialog', { class: 'secure-input-dialog', 'aria-labelledby': 'secure-input-title' });
    const input = el('input', { type: 'password', autocomplete: options.autocomplete || 'current-password', required: true,
      minlength: options.minLength || 0, 'aria-label': options.label || 'Password' });
    const finish = value => { if (dialog.open) dialog.close(); dialog.remove(); resolve(value); };
    const form = el('form', { method: 'dialog', class: 'secure-input-form', onsubmit: event => {
      event.preventDefault();
      if (!input.reportValidity()) return;
      finish(input.value);
    } },
      el('h2', { id: 'secure-input-title', text: title }),
      el('p', { class: 'muted', text: message }),
      el('label', { class: 'field' }, options.label || 'Passphrase', input),
      el('div', { class: 'secure-input-actions' },
        el('button', { type: 'button', class: 'link', text: 'Cancel', onclick: () => finish(null) }),
        el('button', { type: 'submit', class: 'primary', text: options.confirmText || 'Continue' })));
    dialog.append(form);
    dialog.addEventListener('cancel', event => { event.preventDefault(); finish(null); }, { once: true });
    dialog.addEventListener('close', () => dialog.remove(), { once: true });
    document.body.append(dialog);
    dialog.showModal(); input.focus();
  });
}

function askSecretPair(title, message, label, minLength = 12) {
  return new Promise(resolve => {
    const dialog = el('dialog', { class: 'secure-input-dialog', 'aria-labelledby': 'secure-pair-title' });
    const first = el('input', { type: 'password', autocomplete: 'new-password', required: true, minlength: minLength, 'aria-label': label });
    const second = el('input', { type: 'password', autocomplete: 'new-password', required: true, minlength: minLength, 'aria-label': `Confirm ${label}` });
    const finish = value => { if (dialog.open) dialog.close(); dialog.remove(); resolve(value); };
    const form = el('form', { method: 'dialog', class: 'secure-input-form', onsubmit: event => {
      event.preventDefault();
      if (!first.reportValidity() || !second.reportValidity()) return;
      if (first.value !== second.value) { second.setCustomValidity('The entries do not match.'); second.reportValidity(); second.setCustomValidity(''); return; }
      finish(first.value);
    } },
      el('h2', { id: 'secure-pair-title', text: title }),
      el('p', { class: 'muted', text: message }),
      el('label', { class: 'field' }, label, first),
      el('label', { class: 'field' }, `Confirm ${label.toLowerCase()}`, second),
      el('div', { class: 'secure-input-actions' },
        el('button', { type: 'button', class: 'link', text: 'Cancel', onclick: () => finish(null) }),
        el('button', { type: 'submit', class: 'primary', text: 'Continue' })));
    dialog.append(form);
    dialog.addEventListener('cancel', event => { event.preventDefault(); finish(null); }, { once: true });
    dialog.addEventListener('close', () => dialog.remove(), { once: true });
    document.body.append(dialog);
    dialog.showModal(); first.focus();
  });
}

// ---------- helpers ----------
const CURRENCY = 'USD';
const money = c => (c / 100).toLocaleString(undefined, { style: 'currency', currency: CURRENCY });
const pad = n => String(n).padStart(2, '0');
const iso = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;   // local date, not UTC
const parseDate = s => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
const addDays = (s, n) => { const d = parseDate(s); d.setDate(d.getDate() + n); return iso(d); };
const today = () => iso(new Date());
const fmtDay = s => parseDate(s).toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
const fmtShort = s => parseDate(s).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
const fmtWeekday = s => s ? parseDate(s).toLocaleDateString(undefined, { weekday: 'short' }) : '';
const plural = (n, w) => `${n} ${w}${n === 1 ? '' : 's'}`;
const storedTaskReordering = (() => {
  try { return localStorage.getItem('strivetostride-task-reordering') !== 'off'; }
  catch { return true; }
})();

const S = {
  view: 'day', date: today(), dataGroup: 'week', dayLayout: 'modules', planLayout: 'modules', dayModuleLayouts: {}, planModuleLayouts: {}, dayModuleOrder: [], planModuleOrder: [], rules: [], addingGoal: false, dayModule: null, weekModule: null, settingsModule: null,
  reorderTasks: storedTaskReordering, generatedApiKey: null, cmDraft: {},
  draft: { title: '', pts: '', amount: '', reason: '', cat: '' },   // survives re-renders
};

let textCryptoKey = null;
let encryptionState = 0;
let encryptionSalt = null;
let encryptionCheck = null;
let textUnlockPromise = null;
let textSettingsPromise = null;
let offlineCryptoKey = null;
let offlineEnabled = false;
let offlineUser = null;
let offlineKeyUser = null;
let offlineSession = false;
let accountSettings = null;
const decryptedTextCache = new Map();
const ENCRYPTED_TEXT_KEYS = new Set(['notes', 'description', 'detail', 'assignment_title']);
const b64u = bytes => {
  let s = ''; for (const b of new Uint8Array(bytes)) s += String.fromCharCode(b);
  return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
};
const unb64u = value => {
  let s = value.replace(/-/g, '+').replace(/_/g, '/'); s += '='.repeat((4 - s.length % 4) % 4);
  return Uint8Array.from(atob(s), c => c.charCodeAt(0));
};
const isCipherText = value => typeof value === 'string' && /^sts1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/.test(value);
async function deriveTextKey(passphrase, salt) {
  const material = await crypto.subtle.importKey('raw', new TextEncoder().encode(passphrase), 'PBKDF2', false, ['deriveKey']);
  return crypto.subtle.deriveKey({ name: 'PBKDF2', salt: unb64u(salt), iterations: 600000, hash: 'SHA-256' }, material,
    { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
}
async function encryptText(value) {
  if (!textCryptoKey || !value) return value;
  if (isCipherText(value)) { try { await decryptText(value); return value; } catch { /* treat invalid lookalikes as plain text */ } }
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const cipher = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, textCryptoKey, new TextEncoder().encode(value));
  const encoded = `sts1.${b64u(iv)}.${b64u(cipher)}`;
  if (decryptedTextCache.size > 2000) decryptedTextCache.clear();
  decryptedTextCache.set(encoded, value);
  return encoded;
}
async function decryptText(value) {
  if (!isCipherText(value)) return value;
  const cached = decryptedTextCache.get(value);
  if (cached !== undefined) return cached;
  if (!textCryptoKey) {
    if (!textSettingsPromise) {
      textSettingsPromise = rawGet({ view: 'settings' }).then(async settings => {
        accountSettings = settings;
        encryptionState = Number(settings.text_encryption_state) || 0;
        await unlockTextEncryption(settings);
      }).finally(() => { textSettingsPromise = null; });
    }
    await textSettingsPromise;
  }
  const [, iv, cipher] = value.split('.');
  const plain = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64u(iv) }, textCryptoKey, unb64u(cipher));
  const decoded = new TextDecoder().decode(plain);
  if (decryptedTextCache.size > 2000) decryptedTextCache.clear();
  decryptedTextCache.set(value, decoded);
  return decoded;
}
async function transformTextFields(value, transform) {
  if (Array.isArray(value)) return Promise.all(value.map(v => transformTextFields(v, transform)));
  if (!value || typeof value !== 'object') return value;
  const entries = await Promise.all(Object.entries(value).map(async ([key, item]) => [key,
    ENCRYPTED_TEXT_KEYS.has(key) && typeof item === 'string'
      ? await transform(item) : await transformTextFields(item, transform)]));
  return Object.fromEntries(entries);
}
async function unlockTextEncryption(settings, suppliedPassphrase = null) {
  if (textCryptoKey && encryptionSalt === settings.text_encryption_salt) return;
  if (textUnlockPromise) return textUnlockPromise;
  textUnlockPromise = unlockTextEncryptionOnce(settings, suppliedPassphrase);
  try { await textUnlockPromise; } finally { textUnlockPromise = null; }
}
async function unlockTextEncryptionOnce(settings, suppliedPassphrase = null) {
  const username = String(settings.username || offlineUser || localStorage.getItem('sts-offline-user') || '');
  if (suppliedPassphrase === null && username) {
    const saved = await readRememberedKey(username, 'database').catch(() => null);
    if (saved && await verifyKey(saved, settings.text_encryption_check, 'StriveToStride text key check v1')) {
      textCryptoKey = saved; encryptionState = Number(settings.text_encryption_state) || 0;
      encryptionSalt = settings.text_encryption_salt; encryptionCheck = settings.text_encryption_check;
      return;
    }
  }
  const passphrase = suppliedPassphrase ?? await askSecret('Unlock encrypted descriptions', 'Enter your database encryption passphrase to decrypt descriptions in this browser.', { label: 'Encryption passphrase' });
  if (passphrase === null) throw new Error('Encryption unlock cancelled.');
  const key = await deriveTextKey(passphrase, settings.text_encryption_salt);
  try {
    const [, iv, cipher] = String(settings.text_encryption_check || '').split('.');
    const marker = new TextDecoder().decode(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64u(iv) }, key, unb64u(cipher)));
    if (marker !== 'StriveToStride text key check v1') throw new Error('Wrong passphrase.');
  } catch { throw new Error('That passphrase could not unlock your encrypted data.'); }
  textCryptoKey = key;
  encryptionState = Number(settings.text_encryption_state) || 0;
  encryptionSalt = settings.text_encryption_salt;
  encryptionCheck = settings.text_encryption_check;
  if (username) rememberKey(username, 'database', key).catch(() => {});
}

function offlineConfigKey(username) { return `sts-offline-v1:${username}`; }
let offlineDbPromise = null;
function openOfflineDb() {
  if (offlineDbPromise) return offlineDbPromise;
  offlineDbPromise = new Promise((resolve, reject) => {
    const request = indexedDB.open('strivetostride-offline-v1', 2);
    request.onupgradeneeded = () => {
      const db = request.result;
      if (!db.objectStoreNames.contains('cache')) db.createObjectStore('cache', { keyPath: 'key' });
      if (!db.objectStoreNames.contains('outbox')) db.createObjectStore('outbox', { keyPath: 'id' });
      if (!db.objectStoreNames.contains('keys')) db.createObjectStore('keys', { keyPath: 'id' });
    };
    request.onsuccess = () => {
      const db = request.result;
      db.onversionchange = () => { db.close(); offlineDbPromise = null; };
      resolve(db);
    };
    request.onerror = () => { offlineDbPromise = null; reject(request.error); };
  });
  return offlineDbPromise;
}
async function idbRequest(store, mode, action) {
  const db = await openOfflineDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(store, mode), objectStore = tx.objectStore(store);
    const req = action(objectStore);
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
    tx.onerror = () => reject(tx.error);
  });
}
async function readRememberedKey(username, purpose) {
  const record = await idbRequest('keys', 'readonly', store => store.get(`${username}|${purpose}`));
  return record?.cryptoKey || null;
}
async function rememberKey(username, purpose, cryptoKey) {
  if (!username || !cryptoKey) return;
  await idbRequest('keys', 'readwrite', store => store.put({ id: `${username}|${purpose}`, cryptoKey, saved: Date.now() }));
}
async function forgetRememberedKey(username, purpose) {
  if (!username) return;
  await idbRequest('keys', 'readwrite', store => store.delete(`${username}|${purpose}`));
}
async function verifyKey(key, check, expectedMarker) {
  try {
    const [, iv, cipher] = String(check || '').split('.');
    const marker = new TextDecoder().decode(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64u(iv) }, key, unb64u(cipher)));
    return marker === expectedMarker;
  } catch { return false; }
}
function offlineCacheId(key) { return `${offlineUser || ''}|${key}`; }
async function sealLocal(value) {
  if (!offlineCryptoKey) throw new Error('Unlock offline storage first.');
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const data = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, offlineCryptoKey, new TextEncoder().encode(JSON.stringify(value)));
  return { iv: b64u(iv), data: b64u(data) };
}
async function unsealLocal(record) {
  if (!offlineCryptoKey) throw new Error('Unlock offline storage first.');
  const bytes = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64u(record.iv) }, offlineCryptoKey, unb64u(record.data));
  return JSON.parse(new TextDecoder().decode(bytes));
}
async function storeOfflineView(key, value) {
  if (!offlineEnabled || !offlineCryptoKey || !offlineUser) return;
  const sealed = await sealLocal(value);
  await idbRequest('cache', 'readwrite', store => store.put({ key: offlineCacheId(key), ...sealed, updated: Date.now() }));
}
async function readOfflineView(key) {
  if (!offlineEnabled || !offlineCryptoKey || !offlineUser) return undefined;
  const record = await idbRequest('cache', 'readonly', store => store.get(offlineCacheId(key)));
  return record ? unsealLocal(record) : undefined;
}
function newMutationId() {
  if (crypto.randomUUID) return crypto.randomUUID();
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 15) | 64; bytes[8] = (bytes[8] & 63) | 128;
  const hex = [...bytes].map(v => v.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}
async function enqueueOfflineWrite(body) {
  const id = body._mutation_id || newMutationId();
  const sealed = await sealLocal({ ...body, _mutation_id: id });
  await idbRequest('outbox', 'readwrite', store => store.put({ id, user: offlineUser, created: Date.now(), ...sealed }));
  return { ok: true, queued: true, mutation_id: id };
}
async function flushOfflineWrites() {
  if (!offlineEnabled || !offlineCryptoKey || !navigator.onLine || !offlineUser) return;
  const rows = await idbRequest('outbox', 'readonly', store => store.getAll());
  const pendingRows = rows.filter(item => item.user === offlineUser && !item.failed).sort((a, b) => a.created - b.created);
  if (!pendingRows.length) return;
  const remoteSettings = await rawGet({ view: 'settings' });
  const targetEncryptionState = Number(remoteSettings.text_encryption_state) || 0;
  if (targetEncryptionState === 1 && (!textCryptoKey || encryptionSalt !== remoteSettings.text_encryption_salt)) {
    await unlockTextEncryption(remoteSettings);
  } else if (targetEncryptionState === 0 && !textCryptoKey) {
    const cachedSettings = await readOfflineView(JSON.stringify({ view: 'settings' })).catch(() => undefined);
    if (Number(cachedSettings?.text_encryption_state) === 1) await unlockTextEncryption(cachedSettings);
  }
  encryptionState = targetEncryptionState;
  const prepared = await Promise.all(pendingRows.map(async row => {
    const unsealed = await unsealLocal(row);
    const payload = await transformTextFields(unsealed, targetEncryptionState === 1 ? encryptText : decryptText);
    return { row, payload };
  }));
  for (const { row, payload } of prepared) {
    try {
      await fetch('/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) }).then(handle);
      await idbRequest('outbox', 'readwrite', store => store.delete(row.id));
    } catch (error) {
      if (error.status >= 400 && error.status < 500 && ![401, 408, 429].includes(error.status)) {
        row.failed = true;
        row.failure = String(error.message || 'The server rejected this saved change.').slice(0, 300);
        row.failedAt = Date.now();
        await idbRequest('outbox', 'readwrite', store => store.put(row));
        toast('An offline change was rejected and flagged in the local queue. Other changes will still sync.');
        continue;
      }
      return;
    }
  }
  invalidateViews();
  if (S.view && !$('app').hidden) render();
}
async function unlockOfflineStorage(username, suppliedPassphrase = null) {
  if (offlineKeyUser && offlineKeyUser !== username) { offlineEnabled = false; offlineCryptoKey = null; offlineKeyUser = null; }
  offlineUser = username;
  const config = JSON.parse(localStorage.getItem(offlineConfigKey(username)) || 'null');
  if (!config?.enabled) { offlineEnabled = false; offlineCryptoKey = null; offlineKeyUser = null; return false; }
  if (suppliedPassphrase === null) {
    const saved = await readRememberedKey(username, 'offline').catch(() => null);
    if (saved && await verifyKey(saved, config.check, 'StriveToStride offline key check v1')) {
      offlineCryptoKey = saved; offlineKeyUser = username; offlineEnabled = true; return true;
    }
  }
  const passphrase = suppliedPassphrase ?? await askSecret('Unlock offline access', 'Enter the passphrase used to protect this browser’s offline data.', { label: 'Offline passphrase' });
  if (passphrase === null) throw new Error('Offline unlock cancelled.');
  const key = await deriveTextKey(passphrase, config.salt);
  try {
    const [, iv, cipher] = config.check.split('.');
    const marker = new TextDecoder().decode(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64u(iv) }, key, unb64u(cipher)));
    if (marker !== 'StriveToStride offline key check v1') throw new Error();
  } catch { throw new Error('That passphrase could not unlock this device’s offline data.'); }
  offlineCryptoKey = key;
  offlineKeyUser = username;
  offlineEnabled = true;
  rememberKey(username, 'offline', key).catch(() => {});
  return true;
}
async function saveOfflineSettings(enabled, username, passphrase = null) {
  if (!enabled) {
    localStorage.removeItem(offlineConfigKey(username));
    offlineEnabled = false; offlineCryptoKey = null; offlineKeyUser = null; offlineUser = username;
    await forgetRememberedKey(username, 'offline').catch(() => {});
    const cacheRows = await idbRequest('cache', 'readonly', store => store.getAll());
    for (const row of cacheRows.filter(item => item.key.startsWith(`${username}|`))) await idbRequest('cache', 'readwrite', store => store.delete(row.key));
    const outboxRows = await idbRequest('outbox', 'readonly', store => store.getAll());
    for (const row of outboxRows.filter(item => item.user === username)) await idbRequest('outbox', 'readwrite', store => store.delete(row.id));
    await disableLocalSync();
    return;
  }
  const saltBytes = crypto.getRandomValues(new Uint8Array(16));
  const salt = b64u(saltBytes);
  const key = await deriveTextKey(passphrase, salt);
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const data = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, new TextEncoder().encode('StriveToStride offline key check v1'));
  localStorage.setItem(offlineConfigKey(username), JSON.stringify({ enabled: true, salt, check: `sts1.${b64u(iv)}.${b64u(data)}` }));
  offlineUser = username; offlineCryptoKey = key; offlineKeyUser = username; offlineEnabled = true;
  await rememberKey(username, 'offline', key).catch(() => {});
  enableLocalSync().catch(() => {});
}

// Module tables (tasks, goals, check-ins, expenses). Kept separate from ENCRYPTED_TEXT_KEYS, because
// the old task-title rules run on plain titles on the server.
const MODULE_TEXT_KEYS = new Set(['title', 'label', 'notes', 'detail', 'description']);
async function decryptModuleText(value) {
  if (Array.isArray(value)) return Promise.all(value.map(decryptModuleText));
  if (!value || typeof value !== 'object') return value;
  const entries = await Promise.all(Object.entries(value).map(async ([key, item]) => [key,
    MODULE_TEXT_KEYS.has(key) && typeof item === 'string' ? await decryptText(item) : await decryptModuleText(item)]));
  return Object.fromEntries(entries);
}
// Reads a module view (modules-view.php) and decrypts its text fields.
const moduleViewCache = new Map();
const modulePendingReads = new Map();
function cacheModuleView(key, data, generation) {
  if (generation !== cacheGen) return;
  moduleViewCache.delete(key);
  moduleViewCache.set(key, JSON.stringify(data));
  if (moduleViewCache.size > 40) {
    const oldest = [...moduleViewCache.keys()].find(candidate => candidate !== 'view=settings');
    if (oldest) moduleViewCache.delete(oldest);
  }
}
async function moduleFetch(view, params = {}) {
  const query = new URLSearchParams({ view, ...params });
  const key = query.toString();
  if (moduleViewCache.has(key)) {
    const cached = moduleViewCache.get(key);
    moduleViewCache.delete(key);
    moduleViewCache.set(key, cached);
    return JSON.parse(cached);
  }
  if (modulePendingReads.has(key)) return modulePendingReads.get(key);
  const generation = cacheGen;
  const requestOwner = offlineUser;
  const request = fetch(`/modules-view.php?${query}`, { credentials: 'same-origin', cache: 'no-store' })
    .then(handle).then(decryptModuleText).then(data => {
      cacheModuleView(key, data, generation);
      if (generation === cacheGen && requestOwner === offlineUser) storeOfflineView(`modules:${key}`, data).catch(() => {});
      return data;
    }).catch(async error => {
      if (error.status || generation !== cacheGen || requestOwner !== offlineUser) throw error;
      const saved = await readOfflineView(`modules:${key}`).catch(() => undefined);
      if (saved === undefined) throw error;
      offlineSession = !navigator.onLine;
      cacheModuleView(key, saved, generation);
      return saved;
    });
  modulePendingReads.set(key, request);
  try { return await request; }
  finally { if (modulePendingReads.get(key) === request) modulePendingReads.delete(key); }
}
// A Plan save changes every day in that week. Keep already-loaded Day screens in
// step with the acknowledged goal list so switching tabs needs no extra read.
function syncGoalDayCache(weekStart, moduleId, goals) {
  for (const [key, text] of moduleViewCache) {
    const query = new URLSearchParams(key);
    if (query.get('view') !== 'day') continue;
    const day = JSON.parse(text);
    if (day.week_start !== weekStart || !Array.isArray(day.goals)) continue;
    const date = query.get('date');
    const updated = goals.filter(goal => Number(goal.module_id) === Number(moduleId)).map(goal => {
      const checkedDays = Array.isArray(goal.checked_days) ? goal.checked_days.slice() : [];
      return { id: Number(goal.id), module_id: Number(moduleId), title: goal.title,
        target_per_week: Number(goal.target_per_week), category: goal.category || null,
        week_count: checkedDays.length, checked_days: checkedDays,
        checked_today: checkedDays.includes(date) };
    });
    day.goals = day.goals.filter(goal => Number(goal.module_id) !== Number(moduleId)).concat(updated)
      .sort((a, b) => Number(a.id) - Number(b.id));
    moduleViewCache.set(key, JSON.stringify(day));
    storeOfflineView(`modules:${key}`, day).catch(() => {});
  }
}
// Update Settings from the acknowledged write instead of fetching it again.
async function applyModuleMutation(body, result) {
  const change = await decryptModuleText(body);
  if (change.action === 'budget_period_set') {
    for (const [key, text] of moduleViewCache) {
      const data = JSON.parse(text), view = new URLSearchParams(key).get('view');
      if (view === 'settings') {
        const periods = data.budget_periods;
        if (!Array.isArray(periods)) continue;
        const index = periods.findIndex(row => Number(row.budget_id) === Number(change.budget_id) && row.period_start === change.period_start);
        if (index >= 0) periods.splice(index, 1);
        if (change.amount_cents != null) periods.unshift({ budget_id: Number(change.budget_id), period_start: change.period_start, amount_cents: Number(change.amount_cents) });
      } else if (view === 'plan' || view === 'day') {
        for (const budget of data.budgets || []) {
          if (Number(budget.id) !== Number(change.budget_id) || budget.period_start !== change.period_start) continue;
          budget.amount_cents = change.amount_cents == null ? null : Number(change.amount_cents);
          budget.remaining_cents = change.amount_cents == null ? null : Number(change.amount_cents) - Number(budget.spent_cents || 0);
        }
      } else continue;
      moduleViewCache.set(key, JSON.stringify(data));
      storeOfflineView(`modules:${key}`, data).catch(() => {});
    }
    return;
  }
  const pairs = { module: 'modules', point_group: 'point_groups', goal_category: 'goal_categories',
    budget_category: 'budget_categories', budget: 'budgets', checkin: 'checkin_items', task_rule: 'task_rules' };
  const prefix = Object.keys(pairs).find(name => change.action.startsWith(name + '_'));
  if (!prefix) return;
  const operation = change.action.slice(prefix.length + 1);
  const id = Number(result.id ?? change.id);
  if (!id || !['create', 'update', 'delete', 'set'].includes(operation)) return;
  const deletedBudgetIds = new Set();
  const deletedBudgetNames = new Set();
  const moduleDelete = prefix === 'module' && operation === 'delete';
  const budgetDelete = prefix === 'budget' && operation === 'delete';
  if (moduleDelete) for (const [key, text] of moduleViewCache) {
    if (new URLSearchParams(key).get('view') !== 'settings') continue;
    try {
      const settings = JSON.parse(text);
      for (const budget of settings.budgets || []) if (Number(budget.module_id) === id) {
        deletedBudgetIds.add(Number(budget.id)); deletedBudgetNames.add(String(budget.name));
      }
    } catch {}
  }
  for (const [key, text] of moduleViewCache) {
    let data;
    try { data = JSON.parse(text); } catch { continue; }
    const view = new URLSearchParams(key).get('view');
    if (view === 'settings') {
      const collection = pairs[prefix], rows = data[collection];
      if (Array.isArray(rows)) {
        if (moduleDelete) {
          for (const budget of data.budgets || []) if (Number(budget.module_id) === id) {
            deletedBudgetIds.add(Number(budget.id)); deletedBudgetNames.add(String(budget.name));
          }
          data.modules = (data.modules || []).filter(row => Number(row.id) !== id);
          for (const field of ['budgets', 'goal_categories', 'checkin_items', 'task_rules']) {
            if (Array.isArray(data[field])) data[field] = data[field].filter(row => Number(row.module_id) !== id);
          }
          if (Array.isArray(data.budget_categories)) data.budget_categories = data.budget_categories.filter(row => !deletedBudgetIds.has(Number(row.budget_id)));
          if (Array.isArray(data.budget_periods)) data.budget_periods = data.budget_periods.filter(row => !deletedBudgetIds.has(Number(row.budget_id)));
        } else if (budgetDelete) {
          const deleted = rows.find(row => Number(row.id) === id);
          if (deleted) { deletedBudgetIds.add(id); deletedBudgetNames.add(String(deleted.name)); }
          data.budgets = rows.filter(row => Number(row.id) !== id);
          if (Array.isArray(data.budget_categories)) data.budget_categories = data.budget_categories.filter(row => Number(row.budget_id) !== id);
          if (Array.isArray(data.budget_periods)) data.budget_periods = data.budget_periods.filter(row => Number(row.budget_id) !== id);
        } else {
          const index = rows.findIndex(row => Number(row.id) === id);
          if (operation === 'delete') { if (index >= 0) rows.splice(index, 1); }
          else {
            const { action, _mutation_id, ...fields } = change;
            const row = { active: true, sort_order: rows.length, settings: {}, point_group_id: null, ...fields, id };
            if (index >= 0) Object.assign(rows[index], fields, { id });
            else rows.push(row);
            if (change.action === 'budget_create' && Array.isArray(result.categories) && Array.isArray(data.budget_categories)) {
              data.budget_categories.push(...result.categories.map(category => ({ ...category,
                id: Number(category.id), budget_id: Number(category.budget_id), sort_order: Number(category.sort_order) })));
            }
          }
        }
      }
    }
    if (moduleDelete) {
      if (Array.isArray(data.modules)) data.modules = data.modules.filter(row => Number(row.id) !== id);
      for (const field of ['tasks_modules', 'goal_modules']) if (Array.isArray(data[field])) data[field] = data[field].filter(row => Number(row.id) !== id);
      for (const field of ['tasks', 'goals', 'checkins', 'series', 'singles']) if (Array.isArray(data[field])) data[field] = data[field].filter(row => Number(row.module_id) !== id);
      if (Array.isArray(data.budgets)) data.budgets = data.budgets.filter(row => Number(row.module_id) !== id);
      if (Array.isArray(data.budget_series)) data.budget_series = data.budget_series.filter(row => !deletedBudgetIds.has(Number(row.id)));
      for (const group of data.point_groups || []) {
        const members = (data.modules || []).filter(row => row.type === 'tasks' && row.points_enabled && Number(row.point_group_id) === Number(group.id));
        group.day_done = members.reduce((sum, row) => sum + Number(row.day_done || 0), 0);
        group.day_possible = members.reduce((sum, row) => sum + Number(row.day_possible || 0), 0);
      }
    } else if (budgetDelete) {
      if (Array.isArray(data.budgets)) data.budgets = data.budgets.filter(row => !deletedBudgetIds.has(Number(row.id)));
      if (Array.isArray(data.budget_series)) data.budget_series = data.budget_series.filter(row => !deletedBudgetIds.has(Number(row.id)));
      for (const module of data.modules || []) {
        if (module.type !== 'budget' || !Array.isArray(module.items)) continue;
        module.items = module.items.filter(item => !deletedBudgetIds.has(Number(item.id))
          && !(item.id == null && deletedBudgetNames.has(String(item.name))));
        module.spent_cents = module.items.reduce((sum, item) => sum + Number(item.spent_cents || 0), 0);
        module.target_cents = module.items.reduce((sum, item) => sum + Number(item.target_cents || 0), 0);
      }
    }
    if (view === 'settings' || moduleDelete || budgetDelete) {
      moduleViewCache.set(key, JSON.stringify(data));
      storeOfflineView(`modules:${key}`, data).catch(() => {});
    }
  }
}
// Converts every module text value in one direction. Safe to repeat: the server changes only rows still in the old form.
async function migrateModuleText(direction) {
  const dump = await fetch('/modules-view.php?view=text_items', { credentials: 'same-origin', cache: 'no-store' }).then(handle);
  const updates = [];
  for (const item of dump.items || []) {
    const current = String(item.value ?? '');
    const value = direction === 'encrypt' ? await encryptText(current) : await decryptText(current);
    if (value !== current) updates.push({ ...item, value });
  }
  for (let offset = 0; offset < updates.length; offset += 50) {
    await fetch('/modules-api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'text_bulk', direction, updates: updates.slice(offset, offset + 50) }) }).then(handle);
  }
  return updates.length;
}
// Once per account and device: encrypts module text that was copied in plain text (migration 27).
async function catchUpModuleText() {
  const flag = `sts-module-text-v1:${offlineUser || ''}`;
  if (encryptionState !== 1 || !textCryptoKey || localStorage.getItem(flag)) return;
  try {
    await migrateModuleText('encrypt');
    localStorage.setItem(flag, '1');
  } catch (error) {
    console.warn('Module text encryption catch-up failed; it will retry next time.', error);
  }
}

async function runEncryptionMigration(state) {
  const dump = await rawGet({ view: 'encryption_dump' });
  const updates = [];
  for (const item of dump.items || []) {
    const encrypted = state === 2;
    const value = encrypted ? await encryptText(String(item.value ?? '')) : await decryptText(String(item.value ?? ''));
    if (value !== item.value) updates.push({ ...item, value });
  }
  for (let offset = 0; offset < updates.length; offset += 10) {
    await fetch('/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'text_encryption_batch', updates: updates.slice(offset, offset + 10) }) }).then(handle);
  }
  await migrateModuleText(state === 2 ? 'encrypt' : 'decrypt');
  if (state === 3) localStorage.removeItem(`sts-module-text-v1:${offlineUser || ''}`);
  await fetch('/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: 'text_encryption_finish' }) }).then(handle);
  encryptionState = state === 2 ? 1 : 0;
  if (!encryptionState) {
    textCryptoKey = null; encryptionSalt = null; encryptionCheck = null;
    decryptedTextCache.clear();
    await forgetRememberedKey(offlineUser || localStorage.getItem('sts-offline-user'), 'database').catch(() => {});
  }
  invalidateViews();
}
async function enableDatabaseEncryption(settings) {
  if (!crypto?.subtle || !crypto.getRandomValues) throw new Error('This browser does not support secure browser encryption.');
  const first = await askSecretPair('Set database encryption passphrase', 'This encrypts descriptions in the database. If you lose the passphrase, those descriptions cannot be recovered.', 'Encryption passphrase');
  if (first === null) return;
  const salt = b64u(crypto.getRandomValues(new Uint8Array(16)));
  const key = await deriveTextKey(first, salt);
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const cipher = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, new TextEncoder().encode('StriveToStride text key check v1'));
  await confirmEncryptionStepUp();
  await fetch('/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: 'text_encryption_begin', mode: 'enable', salt, check: `sts1.${b64u(iv)}.${b64u(cipher)}` }) }).then(handle);
  textCryptoKey = key; encryptionState = 2; encryptionSalt = salt; encryptionCheck = `sts1.${b64u(iv)}.${b64u(cipher)}`;
  await rememberKey(String(settings.username || offlineUser), 'database', key).catch(() => {});
  await runEncryptionMigration(2);
  toast('Descriptions are now encrypted. Keep your passphrase safe.');
}
async function disableDatabaseEncryption(settings) {
  if (offlineEnabled && navigator.onLine) {
    await flushOfflineWrites();
    const queued = (await idbRequest('outbox', 'readonly', store => store.getAll())).some(row => row.user === offlineUser);
    if (queued) throw new Error('Sync pending offline changes before turning off database encryption.');
  }
  if (!textCryptoKey) await unlockTextEncryption(settings);
  if (!confirm('Decrypt the stored descriptions and turn off database text encryption?')) return;
  await confirmEncryptionStepUp();
  await fetch('/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: 'text_encryption_begin', mode: 'disable' }) }).then(handle);
  encryptionState = 3;
  await runEncryptionMigration(3);
  toast('Database text encryption is off.');
}
async function confirmEncryptionStepUp() {
  if (confirm('Confirm with a passkey? Choose Cancel to enter your current account password.')) {
    await verifySecurityWithPasskey();
  } else {
    const password = await askSecret('Confirm your account', 'Enter your current account password to authorize this security change.', { label: 'Current password' });
    if (password === null) throw new Error('Security confirmation cancelled.');
    await api('stepup_password', { password });
  }
}

let toastTimer;
function toast(msg) {
  const t = $('toast');
  t.textContent = msg;
  t.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.remove('show'), 3500);
}

// ---------- server calls ----------
async function handle(r) {
  if (r.status === 401) { showLogin(); const e = new Error('Signed out'); e.status = 401; throw e; }
  const j = await r.json().catch(() => ({}));
  if (!r.ok) { const e = new Error(j.error || 'HTTP ' + r.status); e.status = r.status; throw e; }
  return j;
}
const READ_API_ENDPOINT = DEMO_MODE ? (document.body.dataset.readApi || '/demo-api.php') : (document.body.dataset.readApi || '/api.php');
const rawGet = params => fetch(READ_API_ENDPOINT + '?' + new URLSearchParams(params), { credentials: 'same-origin' }).then(handle);

// Keep recently viewed data in memory and share in-flight reads, so fast tab taps
// don't start duplicate requests. The version poll invalidates this cache on changes.
const viewCache = new Map();   // request key -> JSON text
const primedAt = new Map();    // request key -> when a write or startup fetch filled the cache
const pendingViews = new Map(); // de-duplicate simultaneous navigation and prefetch reads
let cacheGen = 0;
function invalidateViews() { moduleViewCache.clear(); modulePendingReads.clear(); viewCache.clear(); primedAt.clear(); pendingViews.clear(); cacheGen++; window.invalidateGradesCache?.(); }
const get = (params, { prefetch = false } = {}) => {
  if (params.view === 'ping') return rawGet(params);
  const key = JSON.stringify(params);
  const hit = viewCache.get(key);
  const gen = cacheGen;
  const requestOwner = offlineUser;
  // Cached views stay valid until a write on this device or a sync change clears them.
  if (hit !== undefined) return Promise.resolve(JSON.parse(hit));
  const pending = pendingViews.get(key);
  if (pending) return pending;
  const net = rawGet(params).then(async response => {
    const json = await transformTextFields(response, decryptText);
    const text = JSON.stringify(json);
    if (gen === cacheGen && requestOwner === offlineUser) storeOfflineView(key, json).catch(() => {});
    if (gen === cacheGen) {
      viewCache.set(key, text);
      if (viewCache.size > 40) viewCache.delete(viewCache.keys().next().value);
    }
    return json;
  }).catch(async error => {
    if (error.status || gen !== cacheGen || requestOwner !== offlineUser) throw error;
    const saved = await readOfflineView(key).catch(() => undefined);
    if (saved !== undefined) { offlineSession = !navigator.onLine; return saved; }
    throw error;
  });
  pendingViews.set(key, net);
  net.then(() => { if (pendingViews.get(key) === net) pendingViews.delete(key); }, () => { if (pendingViews.get(key) === net) pendingViews.delete(key); });
  if (hit !== undefined) { net.catch(() => {}); return Promise.resolve(JSON.parse(hit)); }
  return net;
};
const postOne = async body => {
  if (DEMO_MODE) throw new Error('This is a read-only demo. Adding and editing are disabled.');
  const payload = encryptionState ? await transformTextFields(body, encryptText) : { ...body };
  const nonQueueable = new Set(['lms_fetch', 'password_change', 'delete_account', 'stepup_password', 'stepup_verify', 'register_options', 'register_verify', 'external_api_generate', 'text_encryption_begin', 'text_encryption_batch', 'text_encryption_finish']);
  const canQueue = offlineEnabled && offlineCryptoKey && !nonQueueable.has(payload.action);
  if (canQueue) payload._mutation_id ||= newMutationId();   // idempotency only matters if a write may be replayed
  if (!navigator.onLine && canQueue) return enqueueOfflineWrite(payload);
  const dayKey = S.view === 'day' && payload.action !== 'lms_fetch' && /^\d{4}-\d{2}-\d{2}$/.test(S.date || '') ? JSON.stringify({ view: 'day', date: S.date }) : null;
  // Follow-up reads are deferred until the normal sync cycle.
  try {
    const result = await fetch('/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) }).then(handle);
    markSaved();
    if (result && result.view) {
      const view = result.view; delete result.view;
      if (dayKey && payload._return_day === S.date) {
        try {
          const json = await transformTextFields(view, decryptText);
          viewCache.set(dayKey, JSON.stringify(json)); primedAt.set(dayKey, Date.now());
        } catch { /* fall back to a normal fetch */ }
      }
    }
    return result;
  } catch (error) {
    if (error.status || !canQueue) throw error;
    delete payload._return_day;
    return enqueueOfflineWrite(payload);
  }
};

let writeQueue = Promise.resolve();
const post = body => {
  const request = writeQueue.then(() => postOne(body));
  writeQueue = request.catch(() => {});
  return request;
};

async function act(body, { then } = {}) {
  try {
    const r = await post(body);
    if (r.queued) { toast('Saved securely on this device. It will sync when you’re back online.'); return; }
    if (then) then(r);
  } catch (e) {
    if (e.message !== 'Signed out') toast(e.message);
  }
  // The regular sync cycle refreshes the displayed data.
}

function matchPoints(title) {   // mirrors the server: longest substring wins
  const hay = title.toLowerCase();
  let best = null, bestLen = -1;
  for (const r of S.rules) {
    const p = r.pattern.toLowerCase();
    if (p && hay.includes(p) && p.length > bestLen) { best = r.points; bestLen = p.length; }
  }
  return best;
}

// ---------- shared pieces ----------
function dateNav(label, onPrev, onNext, onToday) {
  return el('div', { class: 'datenav' },
    el('button', { class: 'icon', 'aria-label': 'Previous', text: '‹', onclick: onPrev }),
    el('strong', { text: label }),
    el('button', { class: 'icon', 'aria-label': 'Next', text: '›', onclick: onNext }),
    onToday ? el('button', { class: 'link', text: 'Today', onclick: onToday }) : null);
}
function daySwitch(onPrev, onNext) {
  return el('div', { class: 'datenav day-switch', 'aria-label': 'Change day' },
    el('button', { class: 'icon', 'aria-label': 'Previous day', text: '‹', onclick: onPrev }),
    el('button', { class: 'icon', 'aria-label': 'Next day', text: '›', onclick: onNext }));
}
function dayDateControls(selectedDate, onPrev, onNext) {
  const picker = el('input', { type: 'date', class: 'day-date-picker', value: selectedDate, 'aria-label': 'Choose a day', title: 'Choose a day' });
  const updateDate = () => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(picker.value) || picker.value === S.date) return;
    S.date = picker.value;
    S.dayModule = null;
    render();
  };
  picker.addEventListener('input', updateDate);
  picker.addEventListener('change', updateDate);
  const current = selectedDate === today();
  if (!current) {
    return el('div', { class: 'datenav day-date-controls day-date-controls-other', 'aria-label': 'Change day' },
      el('button', { type: 'button', class: 'icon', 'aria-label': 'Previous day', text: '‹', onclick: onPrev }),
      el('span', { class: 'date-picker-label' }, el('strong', { text: fmtDay(selectedDate), 'aria-hidden': 'true' }), picker),
      el('button', { type: 'button', class: 'icon', 'aria-label': 'Next day', text: '›', onclick: onNext }),
      el('button', { type: 'button', class: 'link', text: 'Today', onclick: goToday }));
  }
  const calendar = svgNode('svg', { viewBox: '0 0 24 24', 'aria-hidden': 'true', focusable: 'false' });
  calendar.append(svgNode('path', { d: 'M7 3.75v3.5M17 3.75v3.5M4.5 9h15', fill: 'none', stroke: 'currentColor', 'stroke-width': 1.7, 'stroke-linecap': 'round' }));
  calendar.append(svgNode('rect', { x: 4.5, y: 5.75, width: 15, height: 14.5, rx: 2, fill: 'none', stroke: 'currentColor', 'stroke-width': 1.7 }));
  calendar.append(svgNode('path', { d: 'M8 12.5h2M14 12.5h2M8 16h2M14 16h2', fill: 'none', stroke: 'currentColor', 'stroke-width': 1.4, 'stroke-linecap': 'round' }));
  return el('div', { class: 'datenav day-date-controls is-today', 'aria-label': 'Change day' },
    el('button', { type: 'button', class: 'icon', 'aria-label': 'Previous day', text: '‹', onclick: onPrev }),
    el('button', { type: 'button', class: 'icon', 'aria-label': 'Next day', text: '›', onclick: onNext }),
    el('button', { type: 'button', class: 'icon calendar-date-button', 'aria-label': 'Choose a day', onclick: () => {
      if (typeof picker.showPicker === 'function') { try { picker.showPicker(); return; } catch { /* tap the native input below */ } }
      picker.click();
    } }, calendar), picker);
}
function ordinalDay(day) { const mod100 = day % 100; return `${day}${mod100 >= 11 && mod100 <= 13 ? 'th' : ({ 1: 'st', 2: 'nd', 3: 'rd' }[day % 10] || 'th')}`; }
function dateLabelLong(value) {
  const d = parseDate(value);
  const weekday = d.toLocaleDateString(undefined, { weekday: 'long' });
  const month = d.toLocaleDateString(undefined, { month: 'long' });
  return `${weekday} ${month} ${ordinalDay(d.getDate())}`;
}
function dateWeekday(value) {
  const d = parseDate(value);
  return d.toLocaleDateString(undefined, { weekday: 'long' });
}
function dayViewHeading(selectedDate, onPrev, onNext) {
  const todaySelected = selectedDate === today();
  return el('header', { class: `view-heading day-view-heading${todaySelected ? ' is-today' : ''}` },
    el('div', { class: 'day-heading-copy' },
      el('p', { class: 'day-date-eyebrow', text: 'Strive • Planner' }),
      el('h1', { text: todaySelected ? `Today, ${dateLabelLong(selectedDate)}` : dateWeekday(selectedDate) })),
    dayDateControls(selectedDate, onPrev, onNext));
}
function weekSwitch(onPrev, onNext) {
  return el('div', { class: 'datenav day-switch week-switch', 'aria-label': 'Change week' },
    el('button', { class: 'icon', 'aria-label': 'Previous week', text: '‹', onclick: onPrev }),
    el('button', { class: 'icon', 'aria-label': 'Next week', text: '›', onclick: onNext }));
}
const shift = n => { S.date = addDays(S.date, n); render(); };
function shiftMonth(n) {
  const d = parseDate(S.date), day = d.getDate();
  d.setDate(1); d.setMonth(d.getMonth() + n);
  d.setDate(Math.min(day, new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate()));
  S.date = iso(d); render();
}
const goToday = () => { S.date = today(); render(); };


function orderedModuleKeys(saved, available) {
  const valid = new Set(available);
  const order = Array.isArray(saved) ? saved.filter(key => valid.has(key)) : [];
  for (const key of available) if (!order.includes(key)) order.push(key);
  return order;
}

const moduleOrderRevisions = { day: 0, plan: 0 };
function applyModuleOrder(tab, order) {
  const column = tab === 'day' ? 'day_module_order' : 'plan_module_order';
  S[tab === 'day' ? 'dayModuleOrder' : 'planModuleOrder'] = order.slice();
  if (accountSettings) accountSettings[column] = order.slice();
  for (const [key, value] of viewCache) {
    const data = JSON.parse(value);
    if (Object.prototype.hasOwnProperty.call(data, column)) {
      data[column] = order.slice();
      viewCache.set(key, JSON.stringify(data));
    }
  }
  for (const [key, value] of moduleViewCache) {
    if (new URLSearchParams(key).get('view') !== 'settings') continue;
    const data = JSON.parse(value);
    data[column] = order.slice();
    moduleViewCache.set(key, JSON.stringify(data));
    storeOfflineView(`modules:${key}`, data).catch(() => {});
  }
}
function moduleOrderSettingsCard(tab, title, entries, saved) {
  const keys = orderedModuleKeys(saved, entries.map(entry => entry.key));
  const card = el('section', { class: 'card module-order-card' },
    el('h2', { text: title }),
    el('p', { class: 'muted', text: 'Use the arrows to reorder sections. This order applies to both Modules and List views.' }));
  const move = (index, direction) => {
    const next = keys.slice();
    const target = index + direction;
    if (target < 0 || target >= next.length) return;
    [next[index], next[target]] = [next[target], next[index]];
    const revision = ++moduleOrderRevisions[tab];
    applyModuleOrder(tab, next);
    const replacement = moduleOrderSettingsCard(tab, title, entries, next);
    card.replaceWith(replacement);
    replacement.querySelectorAll('li')[target]?.querySelector(direction > 0 ? '[data-move="down"]' : '[data-move="up"]')?.focus({ preventScroll: true });
    post({ action: 'module_order_save', tab, order: next }).then(() => {
      if (revision === moduleOrderRevisions[tab]) toast(`${tab === 'day' ? 'Day' : 'Plan'} order saved`);
    }).catch(error => {
      if (revision === moduleOrderRevisions[tab]) {
        applyModuleOrder(tab, keys);
        if (replacement.isConnected) replacement.replaceWith(moduleOrderSettingsCard(tab, title, entries, keys));
      }
      toast(error.message || 'The order could not be saved.');
    });
  };
  card.append(el('ol', { class: 'module-order-list' }, keys.map((key, index) => {
    const label = entries.find(item => item.key === key)?.label || key;
    return el('li', {}, el('span', { class: 'body', text: label }),
      el('div', { class: 'module-order-actions' },
        el('button', { type: 'button', class: 'link', text: '↑', 'data-move': 'up', disabled: index === 0,
          'aria-label': `Move ${label} up`, onclick: () => move(index, -1) }),
        el('button', { type: 'button', class: 'link', text: '↓', 'data-move': 'down', disabled: index === keys.length - 1,
          'aria-label': `Move ${label} down`, onclick: () => move(index, 1) })));
  })));
  return card;
}

async function syncLmsRange(from, to) {
  const settings = accountSettings || await rawGet({ view: 'settings' });
  const lms = settings.lms || {};
  if (!lms.enabled) throw new Error('Enable LMS assignments in Settings first.');
  if (!lms.sources?.length) throw new Error('Add an LMS .ics feed in Settings first.');
  const tz = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
  let total = 0, failures = [];
  await Promise.all(lms.sources.map(async source => {
    try {
      const response = await fetch('/api.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'lms_fetch', source_id: source.id, date_from: from, date_to: to, timezone: tz }),
      }).then(handle);
      if (response.applied) {
        total += Number(response.synced) || 0;
        return;
      }
      const assignments = (response.assignments || []).map(item => ({
        external_uid: item.external_uid,
        assignment_title: item.title,
        due_date: item.due_date,
        source_due_date: item.source_due_date,
        points: item.points,
        points_source: item.points_source,
      }));
      const applied = await post({ action: 'lms_sync_apply', source_id: source.id, date_from: from, date_to: to, assignments });
      total += Number(applied.synced) || 0;
    } catch (error) { failures.push(`${source.label}: ${error.message}`); }
  }));
  invalidateViews();
  if (failures.length) toast(`Synced ${total}; ${failures.join(' · ')}`);
  else toast(`Updated ${plural(total, 'assignment')}`);
  await render();
}

function compareLmsAssignments(a, b) {
  return Number(!!a.completed) - Number(!!b.completed)
    || String(a.due_date || '').localeCompare(String(b.due_date || ''))
    || String(a.assignment_title || '').localeCompare(String(b.assignment_title || ''), undefined, { sensitivity: 'base' })
    || Number(a.id) - Number(b.id);
}
function sortLmsAssignmentRows(listNode) {
  if (!listNode) return;
  [...listNode.children]
    .sort((a, b) => compareLmsAssignments(a._lmsAssignment, b._lmsAssignment))
    .forEach(row => listNode.append(row));
}

function lmsAssignmentsSection(rows, from, to, editableDueDates = false) {
  const list = rows || [];
  list.sort(compareLmsAssignments);
  const update = el('button', { class: 'primary lms-update', type: 'button', text: 'Update', 'aria-label': 'Update assignments', title: 'Update assignments from LMS feeds', onclick: async e => {
    const button = e.currentTarget; button.disabled = true; button.textContent = 'Updating…';
    try { await syncLmsRange(from, to); } catch (error) { toast(error.message); }
    finally { button.disabled = false; button.textContent = 'Update'; }
  } });
  const section = el('section', { class: 'module-detail-card lms-assignments' },
    el('div', { class: 'task-section-heading' }, el('h2', { text: 'LMS assignments' }), update));
  if (!list.length) section.append(el('p', { class: 'muted', text: 'No assignments synced for this period. Use Update assignments to check your LMS feed.' }));
  else section.append(el('ul', { class: 'list' }, list.map(item => {
    const canvasFeed = /canvas/i.test(String(item.source_label || ''));
    const courseMatch = canvasFeed ? String(item.assignment_title || '').match(/\s*\[([^\]]+)\]\s*$/) : null;
    const title = courseMatch ? String(item.assignment_title).slice(0, courseMatch.index).trim() : item.assignment_title;
    const courseLabel = courseMatch ? courseMatch[1].replace(/\s*\([^)]*\)\s*$/, '').trim() : item.source_label;
    const checkbox = el('input', { type: 'checkbox', checked: item.completed, 'aria-label': `Mark ${title} complete` });
    const pointLabel = item.points == null ? 'No point rule' : `${plural(item.points, 'pt')}${item.points_source === 'task_rule' ? ' · task rule' : item.points_source === 'lms_rule' ? ' · LMS rule' : ''}`;
    const dueDateEdit = editableDueDates ? el('div', { class: 'lms-date-edit' },
      el('label', {}, el('span', { text: 'Due date' }), el('input', { type: 'date', value: item.due_date, 'aria-label': `Due date for ${title}`, onchange: e => {
        if (e.currentTarget.value && e.currentTarget.value !== item.due_date) act({ action: 'lms_assignment_due_date', id: item.id, due_date: e.currentTarget.value });
      } })),
      item.due_date_override ? el('button', { class: 'link', type: 'button', text: 'Reset', 'aria-label': `Reset ${title} to its feed date`, title: 'Reset to the adjusted Canvas or Learning Suite date', onclick: () => act({ action: 'lms_assignment_due_date', id: item.id, due_date: null }) }) : null) : null;
    const remove = el('button', { class: 'del', type: 'button', text: '×', 'aria-label': `Remove ${title}`, title: 'Remove assignment', onclick: () => {
      const index = list.indexOf(item);
      if (index < 0) return;
      const listNode = row.parentElement;
      const nextRow = row.nextElementSibling;
      list.splice(index, 1);
      row.remove();
      patchLegacyLmsAssignmentCache(item.id, rows => {
        const cachedIndex = rows.findIndex(assignment => Number(assignment.id) === Number(item.id));
        if (cachedIndex >= 0) rows.splice(cachedIndex, 1);
      });
      try {
        queueTaskMutation('/api.php', { action: 'lms_assignment_delete', id: item.id }, `lms-remove:${item.id}`);
      } catch (error) {
        list.splice(Math.min(index, list.length), 0, item);
        if (listNode) listNode.insertBefore(row, nextRow && nextRow.parentElement === listNode ? nextRow : null);
        patchLegacyLmsAssignmentCache(item.id, rows => {
          if (!rows.some(assignment => Number(assignment.id) === Number(item.id))) rows.splice(Math.min(index, rows.length), 0, item);
        });
        toast(error.message || 'Assignment could not be removed.');
      }
    } });
    const row = el('li', { class: item.completed ? 'done' : '' },
      checkbox,
      el('div', { class: 'body' }, el('div', { class: 'title', text: title }), el('div', { class: 'meta', text: `${fmtDay(item.due_date)} · ${pointLabel}` }), dueDateEdit),
      el('span', { class: 'lms-source-label', text: courseLabel || '' }),
      remove);
    row._lmsAssignment = item;
    row.dataset.lmsAssignmentId = String(item.id);
    checkbox.onchange = () => {
      const completed = checkbox.checked;
      const previous = !!item.completed;
      const previousCompletedOn = item.completed_on || null;
      // Update the visible row and cached copies before queuing the server write.
      item.completed = completed;
      item.completed_on = completed ? S.date : null;
      row.classList.toggle('done', completed);
      sortLmsAssignmentRows(row.parentElement);
      updateLegacyLmsCompletionCache(item.id, completed);
      try {
        queueTaskMutation('/api.php', { action: 'lms_assignment_toggle', id: item.id, completed, date: S.date }, `lms-assignment:${item.id}`);
      } catch (error) {
        item.completed = previous;
        item.completed_on = previousCompletedOn;
        checkbox.checked = previous;
        row.classList.toggle('done', previous);
        sortLmsAssignmentRows(row.parentElement);
        updateLegacyLmsCompletionCache(item.id, previous);
        toast(error.message || 'Assignment could not be updated.');
      }
    };
    return row;
  })));
  return section;
}

function patchLegacyLmsAssignmentCache(id, updateRows) {
  const patch = (cache, key, offlineKey) => {
    let data;
    try { data = JSON.parse(cache.get(key)); } catch { return; }
    if (!Array.isArray(data.lms_assignments)) return;
    updateRows(data.lms_assignments, id);
    cache.set(key, JSON.stringify(data));
    storeOfflineView(offlineKey, data).catch(() => {});
  };
  for (const key of viewCache.keys()) patch(viewCache, key, key);
  for (const key of moduleViewCache.keys()) patch(moduleViewCache, key, `modules:${key}`);
}
function updateLegacyLmsCompletionCache(id, completed) {
  patchLegacyLmsAssignmentCache(id, rows => {
    const assignment = rows.find(item => Number(item.id) === Number(id));
    if (!assignment) return;
    assignment.completed = completed;
    assignment.completed_on = completed ? S.date : null;
  });
  document.querySelectorAll('[data-lms-assignment-id]').forEach(row => {
    if (Number(row.dataset.lmsAssignmentId) !== Number(id)) return;
    row.classList.toggle('done', completed);
    const checkbox = row.querySelector('input[type="checkbox"]');
    if (checkbox) checkbox.checked = completed;
    if (row._lmsAssignment) {
      row._lmsAssignment.completed = completed;
      row._lmsAssignment.completed_on = completed ? S.date : null;
    }
    sortLmsAssignmentRows(row.parentElement);
  });
}

function lmsPlanningSection(d) {
  const week = d.week;
  const assignments = lmsAssignmentsSection(d.lms_assignments, week.week_start, week.week_end, true);
  if (week.lms_combine_points) return assignments;
  const goal = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 1000, placeholder: 'e.g. 15', value: week.lms_points_goal == null ? '' : String(week.lms_points_goal), 'aria-label': 'Weekly LMS assignment points goal' });
  const target = week.lms_points_goal ?? Math.max(week.lms_planned_points, 1);
  const progressText = week.lms_points_goal == null
    ? `${week.lms_done_points} LMS assignment points completed · ${week.lms_planned_points} planned`
    : `${week.lms_done_points} of ${week.lms_points_goal} LMS assignment points completed · ${week.lms_planned_points} planned`;
  const goalSection = el('section', { class: 'module-detail-card lms-points-goal' },
    el('h2', { text: 'Weekly LMS points goal' }),
    el('p', { class: 'muted', text: 'This target tracks completed LMS assignment points separately from task points.' }),
    el('label', { class: 'field' }, 'Points goal for the week', goal),
    el('button', { class: 'primary', text: 'Save LMS points goal', onclick: () => act({ action: 'lms_points_save', date: S.date, points_goal: goal.value === '' ? null : Number(goal.value) }, { then: () => toast('LMS points goal saved') }) }),
    el('progress', { max: Math.max(target, 1), value: Math.min(week.lms_done_points, Math.max(target, 1)), 'aria-label': `LMS points progress: ${progressText}` }),
    el('p', { class: 'summary', text: progressText }));
  return el('div', { class: 'lms-plan-stack' }, goalSection, assignments);
}

function lmsSettingsPanel(s) {
  const lms = s.lms || { enabled: false, use_task_point_rules: true, combine_points: false, due_date_offset_days: 0, sources: [], exclude_rules: [], point_rules: [], task_rules: [] };
  const switcher = el('button', { type: 'button', class: 'ios-switch', role: 'switch', 'aria-checked': lms.enabled ? 'true' : 'false', 'aria-label': 'Enable LMS assignment feeds',
    onclick: () => act({ action: 'lms_settings_save', enabled: !lms.enabled, use_task_point_rules: lms.use_task_point_rules, combine_points: lms.combine_points }, { then: () => toast(lms.enabled ? 'LMS module disabled' : 'LMS module enabled') }) }, el('span', { class: 'ios-switch-knob', 'aria-hidden': 'true' }));
  const base = el('section', { class: 'card security-option' },
    el('h2', { text: 'LMS assignments' }),
    el('p', { class: 'muted', text: 'Import assignments from BYU Learning Suite or BYU Canvas using a private HTTPS .ics feed link. Feeds are fetched when you choose Update in Day or Plan; assignment data is scoped to your account.' }),
    el('div', { class: 'api-enable-row' }, el('span', { text: lms.enabled ? 'LMS assignments are on' : 'LMS assignments are off' }), switcher),
    el('p', { class: 'muted', text: 'Treat feed URLs as passwords: anyone with a feed URL may be able to read its calendar. The app accepts only HTTPS feeds hosted at learningsuite.byu.edu or byu.instructure.com.' }));
  const label = el('input', { maxlength: 100, placeholder: 'Class name, e.g. Biology 101', autocomplete: 'off', 'aria-label': 'LMS feed label' });
  const url = el('input', { type: 'url', maxlength: 3000, placeholder: 'https://… .ics feed URL', autocomplete: 'off', 'aria-label': 'LMS ICS feed URL', required: true });
  const sources = el('section', { class: 'card' }, el('h2', { text: 'Class feeds' }),
    el('form', { class: 'row-form lms-source-form', onsubmit: e => { e.preventDefault(); act({ action: 'lms_source_add', label: label.value.trim() || 'LMS class', feed_url: url.value.trim() }, { then: () => { label.value = ''; url.value = ''; toast('Class feed added'); } }); } }, label, url, el('button', { class: 'primary', text: 'Add feed' })),
    lms.sources.length ? el('ul', { class: 'list' }, lms.sources.map(source => el('li', {},
      el('div', { class: 'body' }, el('div', { class: 'title', text: source.label }), el('div', { class: 'meta', text: source.host || 'Feed URL needs attention' })),
      el('button', { class: 'del', text: '×', 'aria-label': `Remove ${source.label}`, onclick: () => { if (confirm(`Remove ${source.label} and its imported assignments?`)) act({ action: 'lms_source_delete', id: source.id }); } }))))
      : el('p', { class: 'muted', text: 'No class feeds added yet.' }));
  const excludePhrase = el('input', { maxlength: 100, placeholder: 'Phrase to ignore, e.g. office hours', autocomplete: 'off', 'aria-label': 'Assignment phrase to exclude' });
  const excludes = el('section', { class: 'card' }, el('h2', { text: 'Ignore assignment phrases' }),
    el('p', { class: 'muted', text: 'Assignments whose title contains a phrase here will not be imported.' }),
    el('form', { class: 'row-form', onsubmit: e => { e.preventDefault(); if (excludePhrase.value.trim()) act({ action: 'lms_rule_add', rule_type: 'exclude', pattern: excludePhrase.value.trim() }, { then: () => { excludePhrase.value = ''; toast('Phrase added'); } }); } }, excludePhrase, el('button', { class: 'primary', text: 'Add phrase' })),
    lms.exclude_rules.length ? el('ul', { class: 'list' }, lms.exclude_rules.map(rule => el('li', {}, el('div', { class: 'body', text: rule.pattern }), el('button', { class: 'del', text: '×', 'aria-label': 'Delete phrase', onclick: () => act({ action: 'lms_rule_delete', id: rule.id }) })))) : el('p', { class: 'muted', text: 'No phrases excluded.' }));
  const rulePattern = el('input', { maxlength: 100, placeholder: 'Title contains…', autocomplete: 'off', 'aria-label': 'LMS points matching phrase' });
  const rulePoints = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 1000, placeholder: 'pts', 'aria-label': 'Points for matching assignment' });
  const taskRuleSwitch = el('button', { type: 'button', class: 'ios-switch', role: 'switch', 'aria-checked': lms.use_task_point_rules ? 'true' : 'false', 'aria-label': 'Apply task point rules to LMS assignments',
    onclick: () => act({ action: 'lms_settings_save', enabled: lms.enabled, use_task_point_rules: !lms.use_task_point_rules, combine_points: lms.combine_points }, { then: () => toast('LMS point rule preference saved') }) }, el('span', { class: 'ios-switch-knob', 'aria-hidden': 'true' }));
  const combinePointsSwitch = el('button', { type: 'button', class: 'ios-switch', role: 'switch', 'aria-checked': lms.combine_points ? 'true' : 'false', 'aria-label': 'Combine LMS assignment points with task points',
    onclick: () => act({ action: 'lms_settings_save', enabled: lms.enabled, use_task_point_rules: lms.use_task_point_rules, combine_points: !lms.combine_points }, { then: () => toast(lms.combine_points ? 'LMS points are separate' : 'LMS points are combined with task points') }) }, el('span', { class: 'ios-switch-knob', 'aria-hidden': 'true' }));
  const points = el('section', { class: 'card' }, el('h2', { text: 'Assignment point values' }),
    el('p', { class: 'muted', text: 'LMS-specific phrase rules take priority. If none match, optionally apply the same longest-match rules used for task points.' }),
    el('form', { class: 'row-form', onsubmit: e => { e.preventDefault(); if (rulePattern.value.trim() && rulePoints.value !== '') act({ action: 'lms_rule_add', rule_type: 'points', pattern: rulePattern.value.trim(), points: Number(rulePoints.value) }, { then: () => { rulePattern.value = ''; rulePoints.value = ''; toast('LMS points rule added'); } }); } }, rulePattern, rulePoints, el('button', { class: 'primary', text: 'Add rule' })),
    lms.point_rules.length ? el('ul', { class: 'list' }, lms.point_rules.map(rule => el('li', {}, el('div', { class: 'body', text: `“${rule.pattern}” → ${plural(rule.points, 'pt')}` }), el('button', { class: 'del', text: '×', 'aria-label': 'Delete points rule', onclick: () => act({ action: 'lms_rule_delete', id: rule.id }) })))) : el('p', { class: 'muted', text: 'No LMS-specific point rules.' }),
    el('div', { class: 'api-enable-row' }, el('span', { text: 'Apply task points rules when no LMS rule matches' }), taskRuleSwitch),
    el('div', { class: 'api-enable-row' }, el('span', { text: 'Combine assignment points with task points' }), combinePointsSwitch),
    el('p', { class: 'muted', text: lms.combine_points ? 'Completed LMS assignments count toward Day, Plan, and Data task-point totals.' : 'LMS points stay separate. Set a weekly LMS points goal in the Plan assignment module.' }),
    lms.use_task_point_rules && lms.task_rules.length ? el('p', { class: 'muted', text: `${plural(lms.task_rules.length, 'task point rule')} available` }) : null);
  const dateOffset = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 30, step: 1, value: String(lms.due_date_offset_days || 0), 'aria-label': 'Days to move imported due dates earlier' });
  const dateAdjustment = el('section', { class: 'card' },
    el('h2', { text: 'Assignment due dates' }),
    el('p', { class: 'muted', text: 'Move imported assignments earlier by this many days. Changing this setting updates imported due dates unless you set an assignment date manually in Plan.' }),
    el('label', { class: 'field' }, 'Days earlier (0–30)', dateOffset),
    el('button', { class: 'primary', text: 'Save due date setting', onclick: () => act({ action: 'lms_due_date_offset_save', days: Number(dateOffset.value) }, { then: () => toast('Assignment due date setting saved') }) }));
  return el('div', { class: 'settings-display-layout' }, base, sources, excludes, points, dateAdjustment);
}

// ---------- DAY ----------
async function renderDay(epoch) {
  const selectedDate = /^\d{4}-\d{2}-\d{2}$/.test(S.date || '') ? S.date : today();
  if (S.date !== selectedDate) S.date = selectedDate;
  // Use the same module-based Day screen consistently; legacy rendering can
  // otherwise reappear when an old localStorage flag or stale browser state is present.
  if (!DEMO_MODE && typeof renderModuleDayScreen === 'function') return renderModuleDayScreen(selectedDate, epoch);
  const d = await get({ view: 'day', date: selectedDate });
  // Ignore an older response if the user changed days before it finished loading.
  if (!renderIsCurrent(epoch, 'day') || selectedDate !== S.date) return;
  const spentToday = d.expenses.reduce((a, e) => a + e.amount_cents, 0);
  const week = d.week;
  const pace = d.day_progress;
  // Show a suggested share of the remaining weekly plan. If today's progress
  // already exceeds that share, let the pace rise with it; later days will
  // then naturally have a smaller suggested share as the week advances.
  const pointsDailyTarget = week.points_goal == null ? null
    : Math.max(pace.points_today, Math.round(Math.max(0, week.points_goal - pace.points_before_today) / pace.days_left));
  // Account for expenses already recorded on any other day this week,
  // including future-dated expenses, before suggesting a pace for this day.
  const budgetDailyTarget = week.budget_cents == null ? null
    : Math.max(spentToday, Math.round(Math.max(0, week.budget_cents - (week.spent_cents - spentToday)) / pace.days_left));
  const todaySelected = selectedDate === today();
  const periodLabel = todaySelected ? 'today' : fmtDay(selectedDate);
  const periodSuffix = todaySelected ? 'today' : `on ${periodLabel}`;

  const customModules = d.custom_modules || [];
  const customById = key => typeof key === 'string' && key.startsWith('cm-') ? customModules.find(m => `cm-${m.id}` === key) : null;
  if (S.dayModule && S.dayModule.startsWith('cm-') && !customById(S.dayModule)) S.dayModule = null;   // module was removed
  if (S.dayModule) {
    const module = S.dayModule;
    const custom = customById(module);
    const content = custom ? customModuleSection(custom, true)
      : module === 'tasks' ? tasksSection(d)
      : module === 'budget' ? dayBudgetSection(d)
      : module === 'assignments' ? lmsAssignmentsSection(d.lms_assignments, selectedDate, selectedDate)
      : goalsSection(d);
    const moduleDateNav = todaySelected
      ? () => daySwitch(() => shift(-1), () => shift(1))
      : () => dateNav(fmtDay(selectedDate), () => shift(-1), () => shift(1), goToday);
    showModuleScreen('day', module, custom ? custom.name : module === 'tasks' ? 'Tasks' : module === 'budget' ? 'Budget & spending' : module === 'assignments' ? 'LMS assignments' : 'Goals',
      todaySelected ? `Today, ${fmtDay(selectedDate)}` : fmtDay(selectedDate), content, moduleDateNav);
    return;
  }
  leaveOverviewMode();
  const heading = dayViewHeading(selectedDate, () => shift(-1), () => shift(1));
  const summary = el('div', { class: 'day-summary' },
    el('span', { class: 'summary-chip points-summary-chip', text: pointsDailyTarget == null
      ? `${pace.points_today} ${week.lms_combine_points ? 'pts' : 'task pts'} ${periodSuffix} · no weekly goal`
      : `${pace.points_today} / ${pointsDailyTarget} ${week.lms_combine_points ? 'pts' : 'task pts'} ${periodSuffix}` }),
    el('span', { class: 'summary-chip budget-summary-chip', text: budgetDailyTarget == null
      ? `${money(spentToday)} net spent ${periodSuffix} · no weekly budget`
      : `${money(spentToday)} / ${money(budgetDailyTarget)} ${periodSuffix}` }),
    el('span', { class: 'pace-note', text: week.lms_combine_points ? 'Suggested points pace from your weekly plan; not a daily goal.' : 'Suggested task-points pace from your weekly plan; not a daily goal.' }));
  const dayModuleKeys = ['tasks', 'budget', 'goals', ...(d.lms_enabled ? ['assignments'] : []), ...customModules.map(m => `cm-${m.id}`)];
  const dayOrder = orderedModuleKeys(S.dayModuleOrder, dayModuleKeys);
  const daySection = key => {
    if (key === 'tasks') return tasksSection(d);
    if (key === 'budget') return dayBudgetSection(d);
    if (key === 'goals') return goalsSection(d);
    if (key === 'assignments') return lmsAssignmentsSection(d.lms_assignments, selectedDate, selectedDate);
    const custom = customById(key); return custom ? customModuleSection(custom) : null;
  };
  const blockFor = key => {
    const kind = key.startsWith('cm-') ? 'custom' : key === 'assignments' ? 'assignments' : key;
    const layout = moduleLayout('day', key) === 'list' ? 'list' : 'card';
    return el('section', { class: `preview-module preview-layout-${layout} module-kind-${kind}`,
      'data-module-key': `day-${key}` }, daySection(key));
  };
  const primaryKeys = dayOrder.filter(key => !['budget', 'goals'].includes(key));
  const secondaryKeys = dayOrder.filter(key => ['budget', 'goals'].includes(key));
  replaceContent(heading, summary,
    el('div', { class: `day-preview-layout${secondaryKeys.length ? ' has-secondary' : ''}` },
      el('div', { class: 'day-main-column' }, primaryKeys.length
        ? primaryKeys.map(blockFor) : el('p', { class: 'muted', text: 'No modules yet.' })),
      secondaryKeys.length ? el('div', { class: 'day-side-column' }, secondaryKeys.map(blockFor)) : null));
}

function customModuleSection(m, inModule = false) {
  if (m.module_type === 'shopping_list') return shoppingListSection(m, inModule);
  if (m.module_type === 'simple_list') return simpleListSection(m, 'day', inModule);
  const sec = el('section', { class: 'card custom-module' }, inModule ? null : el('h2', { text: m.name }));
  if (!m.items.length) {
    sec.append(el('p', { class: 'muted', text: 'No inputs yet. Add them in Settings → Custom Modules.' }));
    return sec;
  }
  const checked = m.items.filter(i => i.checked);
  const earned = checked.reduce((n, i) => n + i.earned, 0);
  sec.append(el('p', { class: 'muted', text: `${checked.length} of ${m.items.length} checked${earned ? ` · ${plural(earned, 'pt')} earned` : ''}` }),
    el('ul', { class: 'list cm-list' }, m.items.map(customItemRow)));
  return sec;
}

function patchShoppingCaches(moduleId, updateItems) {
  const updateMap = (cache, isModuleCache) => {
    for (const [key, text] of cache) {
      let data;
      try { data = JSON.parse(text); } catch { continue; }
      const module = data.custom_modules?.find(item => Number(item.id) === Number(moduleId));
      if (!module || !Array.isArray(module.items)) continue;
      updateItems(module.items);
      cache.set(key, JSON.stringify(data));
      if (isModuleCache) storeOfflineView(`modules:${key}`, data).catch(() => {});
      else storeOfflineView(key, data).catch(() => {});
    }
  };
  updateMap(viewCache, false);
  updateMap(moduleViewCache, true);
}

function shoppingListSection(m, inModule = false, inSettings = false) {
  const label = el('input', { placeholder: 'Add an item', maxlength: 255, autocomplete: 'off', 'aria-label': `New list item for ${m.name}` });
  const list = el('ul', { class: 'list cm-list' });
  const empty = el('p', { class: 'muted', text: 'This list is empty. Add your first item below.' });
  const renderItem = item => {
    const row = el('li', { class: item.checked ? 'cm-item done' : 'cm-item' });
    const checkbox = el('input', { type: 'checkbox', checked: item.checked, 'aria-label': `Mark ${item.label} as ${item.checked ? 'not done' : 'done'}`, onchange: () => {
      const previous = !!item.checked;
      item.checked = checkbox.checked;
      row.classList.toggle('done', item.checked);
      patchShoppingCaches(m.id, items => { const cached = items.find(x => Number(x.id) === Number(item.id)); if (cached) cached.checked = item.checked; });
      try {
        queueTaskMutation('/api.php', { action: 'cm_shopping_item_toggle', id: item.id, checked: item.checked }, `shopping-toggle:${item.id}`);
      } catch (error) {
        item.checked = previous;
        checkbox.checked = previous;
        row.classList.toggle('done', previous);
        patchShoppingCaches(m.id, items => { const cached = items.find(x => Number(x.id) === Number(item.id)); if (cached) cached.checked = previous; });
        toast(error.message || 'Could not update this item.');
      }
    } });
    const remove = el('button', { class: 'del', text: '×', 'aria-label': `Remove ${item.label}`, onclick: () => {
      const index = m.items.indexOf(item);
      if (index < 0) return;
      m.items.splice(index, 1);
      patchShoppingCaches(m.id, items => { const i = items.findIndex(x => Number(x.id) === Number(item.id)); if (i >= 0) items.splice(i, 1); });
      paintItems();
      try {
        queueTaskMutation('/api.php', { action: 'cm_item_remove', id: item.id }, `shopping-remove:${item.id}`);
      } catch (error) {
        m.items.splice(Math.min(index, m.items.length), 0, item);
        patchShoppingCaches(m.id, items => { if (!items.some(x => Number(x.id) === Number(item.id))) items.splice(Math.min(index, items.length), 0, { ...item }); });
        paintItems();
        toast(error.message || 'Could not remove this item.');
      }
    } });
    row.append(checkbox,
      el('div', { class: 'body' }, el('div', { class: 'title', text: item.label })),
      remove);
    return row;
  };
  function paintItems() {
    list.replaceChildren(...m.items.map(renderItem));
    list.hidden = !m.items.length;
    empty.hidden = !!m.items.length;
  }
  paintItems();
  const form = el('form', { class: 'row-form cm-add-item', onsubmit: event => {
    event.preventDefault();
    const value = label.value.trim();
    if (!value) return;
    const item = { id: -Date.now(), label: value, checked: false };
    label.value = '';
    m.items.push(item);
    patchShoppingCaches(m.id, items => { if (!items.some(x => Number(x.id) === Number(item.id))) items.push({ ...item }); });
    paintItems();
    try {
      queueTaskMutation('/api.php', { action: 'cm_shopping_item_add', module_id: m.id, label: value,
        local_custom_item_id: item.id }, `shopping-add:${item.id}`);
    } catch (error) {
      m.items = m.items.filter(x => x !== item);
      patchShoppingCaches(m.id, items => { const i = items.findIndex(x => Number(x.id) === Number(item.id)); if (i >= 0) items.splice(i, 1); });
      label.value = value;
      paintItems();
      toast(error.message || 'Could not add this item.');
    }
  } }, label, el('button', { class: 'primary', text: 'Add item' }));
  return el('section', { class: inSettings ? 'shopping-list-day' : 'card custom-module shopping-list-day' },
    inModule || inSettings ? null : el('h2', { text: m.name }),
    form, empty, list);
}

function simpleListSection(m, scope, inModule = false) {
  const date = S.date;
  const isPlan = scope === 'plan';
  const title = el('input', { placeholder: isPlan ? 'Add a weekly item' : 'Add an item for this day', maxlength: 255, autocomplete: 'off', 'aria-label': 'List item' });
  const points = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 100, class: 'pts-in', placeholder: 'pts (optional)', 'aria-label': 'Optional points' });
  const formParts = [title, points];
  let repeat = null;
  if (isPlan) {
    repeat = el('select', { 'aria-label': 'Repeat this item' },
      el('option', { value: 'none', text: 'Does not repeat this week' }),
      el('option', { value: 'daily', text: 'Every day' }),
      el('option', { value: 'weekly', text: 'Every week' }));
    formParts.push(repeat);
  }
  formParts.push(el('button', { class: 'primary', text: 'Add item' }));
  const form = el('form', { class: 'row-form cm-add-item simple-list-add', onsubmit: event => {
    event.preventDefault();
    if (!title.value.trim()) return;
    act({ action: 'cm_list_item_add', module_id: m.id, label: title.value.trim(), points: points.value === '' ? null : Number(points.value), scope, date, repeat_mode: repeat?.value || 'none' });
  } }, formParts);
  const rows = m.items.map(item => {
    const completedOn = item.completion_date ? fmtWeekday(item.completion_date) : (item.completion_dates?.[0] ? fmtWeekday(item.completion_dates[0]) : '');
    const repeatLabel = item.repeat_mode === 'daily' ? 'Every day' : item.repeat_mode === 'weekly' ? 'Once each week' : (isPlan || item.scope === 'week') ? 'This week' : 'Today only';
    const done = isPlan ? Number(item.completed_count) > 0 : item.checked;
    const progressText = isPlan ? (item.repeat_mode === 'daily' ? `${item.completed_count || 0} / ${item.scheduled_days || 7} days done` : done && completedOn ? `Done ${completedOn}` : done ? 'Done' : '') : item.checked && item.repeat_mode !== 'daily' && completedOn ? `Done ${completedOn}` : '';
    const metaText = [item.points ? plural(item.points, 'pt') : '', repeatLabel, isPlan ? `Due ${fmtShort(item.due_date)}` : '', progressText].filter(Boolean).join(' · ');
    const contents = [el('div', { class: 'title', text: item.label }), metaText ? el('div', { class: 'meta', text: metaText }) : null];
    const remove = el('button', { type: 'button', class: 'del', text: '×', 'aria-label': `Remove ${item.label}`, onclick: () => {
      if (confirm(`Remove “${item.label}” from this custom list? Past completions stay in your history.`)) act({ action: 'cm_item_remove', id: item.id });
    } });
    if (isPlan) return el('li', { class: 'cm-item' }, el('div', { class: 'body' }, contents), remove);
    const cb = el('input', { type: 'checkbox', checked: item.checked, 'aria-label': item.label, onchange: () => act({ action: 'cm_list_check', id: item.id, date, checked: cb.checked }) });
    return el('li', { class: 'cm-item' }, cb, el('div', { class: 'body' }, contents), remove);
  });
  const section = el('section', { class: 'card custom-module simple-list-section' }, inModule ? null : el('h2', { text: m.name }),
    rows.length ? el('ul', { class: 'list cm-list' }, rows) : el('p', { class: 'muted', text: isPlan ? 'No items planned for this week yet.' : 'No items for this day yet.' }),
    form);
  return section;
}

function customItemRow(i) {
  const key = `${i.id}:${S.date}`;
  const cb = el('input', {
    type: 'checkbox', checked: i.checked, 'aria-label': i.label,
    onchange: () => {
      const written = (S.cmDraft[key] ?? i.detail ?? '').trim();
      if (!cb.checked && i.ask_detail && written && !confirm('Unchecking removes the details you wrote for this item. Continue?')) { cb.checked = true; return; }
      delete S.cmDraft[key];
      act({ action: 'cm_check', id: i.id, date: S.date, checked: cb.checked });
    },
  });
  const li = el('li', { class: 'cm-item' }, cb, el('div', { class: 'body' },
    el('div', { class: 'title', text: i.label }),
    i.points ? el('div', { class: 'meta', text: plural(i.points, 'pt') }) : null));
  if (i.checked && i.ask_detail) {
    const ta = el('textarea', { class: 'cm-detail-input', rows: 2, maxlength: 2000, placeholder: 'Add more detail (optional)', 'aria-label': `Details for ${i.label}` });
    ta.value = S.cmDraft[key] ?? i.detail ?? '';
    ta.addEventListener('input', () => { S.cmDraft[key] = ta.value; });
    ta.addEventListener('change', () => act({ action: 'cm_detail', id: i.id, date: S.date, detail: ta.value }, { then: () => { delete S.cmDraft[key]; } }));
    li.append(el('div', { class: 'cm-detail' }, ta));
  }
  return li;
}

function dayBudgetSection(d) {
  return spendSection(d);
}

function viewHeading(title, subtitle, onPrev, onNext, onToday) {
  return el('header', { class: 'view-heading' },
    el('div', {}, el('p', { class: 'eyebrow', text: 'STRIVE · PLANNER' }), el('h1', { text: title })),
    onPrev ? dateNav(subtitle, onPrev, onNext, onToday) : subtitle ? el('p', { class: 'heading-subtitle', text: subtitle }) : null);
}

function moduleCard(view, key, title, summary, description, kind = '') {
  return el('button', {
    type: 'button', class: `module-card module-${view}-${key}${kind ? ` module-kind-${kind}` : ''}`, 'data-module-key': `${view}-${key}`, 'aria-haspopup': 'dialog',
    onclick: () => enterModule(view, key),
  },
    el('span', { class: 'module-card-top' }, el('strong', { text: title }), el('span', { class: 'module-arrow', 'aria-hidden': 'true', text: '›' })),
    el('span', { class: 'module-card-summary', text: summary }),
    el('span', { class: 'module-card-description', text: description }));
}

function enterModule(view, key) {
  const prop = ({ day: 'dayModule', week: 'weekModule', settings: 'settingsModule' })[view];
  S[prop] = key;
  render();
}
function leaveOverviewMode() {
  document.body.classList.remove('module-open');
  $('nav').hidden = false;
}
function showModuleScreen(view, key, title, subtitle, content, dateControls = null) {
  document.body.classList.add('module-open');
  $('nav').hidden = true;
  const close = () => leaveModule(view, key);
  const panel = el('section', { class: `module-screen module-screen-${view}-${key}`, role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'module-screen-title', tabindex: '-1' },
    el('header', { class: 'module-screen-header' },
      el('button', { type: 'button', class: 'module-back', onclick: close }, '‹', el('span', { text: 'Back' })),
      el('div', {}, el('p', { class: 'eyebrow', text: `${({day:'DAY',week:'WEEK',settings:'SETTINGS'})[view]} · ${subtitle}` }),
        el('h1', { id: 'module-screen-title', text: title }))),
    dateControls ? dateControls() : null,
    content);
  replaceContent(panel);
  panel.querySelector('.module-back').focus({ preventScroll: true });
}
function leaveModule(view, key) {
  const prop = ({ day: 'dayModule', week: 'weekModule', settings: 'settingsModule' })[view];
  if (S[prop] !== key) return;
  if (view === 'settings' && key === 'more') S.generatedApiKey = null;
  S[prop] = null;
  document.body.classList.remove('module-open');
  $('nav').hidden = false;
  render().then(() => document.querySelector(`[data-module-key="${view}-${key}"]`)?.focus({ preventScroll: true }));
}

function tasksSection(d) {
  const reorderSwitch = el('button', {
    type: 'button', class: 'ios-switch', role: 'switch',
    'aria-checked': S.reorderTasks ? 'true' : 'false', 'aria-label': 'Reorder tasks',
    onclick: () => {
      S.reorderTasks = !S.reorderTasks;
      try { localStorage.setItem('strivetostride-task-reordering', S.reorderTasks ? 'on' : 'off'); } catch {}
      render();
    },
  }, el('span', { class: 'ios-switch-knob', 'aria-hidden': 'true' }));
  const sec = el('section', { class: 'card' },
    el('div', { class: 'task-section-heading' },
      el('h2', { text: 'Tasks' }),
      el('div', { class: 'task-reorder-setting' }, el('span', { text: 'Reorder' }), reorderSwitch)));
  const title = el('input', { placeholder: 'Add a task', maxlength: 255, autocomplete: 'off', value: S.draft.title, 'aria-label': 'Task' });
  const pts = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 100, class: 'pts-in', placeholder: 'pts', value: S.draft.pts, 'aria-label': 'Points' });
  const removeLocal = task => {
    d.tasks = d.tasks.filter(item => Number(item.id) !== Number(task.id));
    d.carried = d.carried.filter(item => Number(item.id) !== Number(task.id));
    updateLegacyDayCache(S.date, cached => {
      cached.tasks = (cached.tasks || []).filter(item => Number(item.id) !== Number(task.id));
      cached.carried = (cached.carried || []).filter(item => Number(item.id) !== Number(task.id));
    });
  };
  const taskList = el('ul', { class: 'list task-reorder-list' }, d.tasks.length
    ? d.tasks.slice().sort((a, b) => Number(!!a.done) - Number(!!b.done)
      || (Number(a.sort_order ?? Number.MAX_SAFE_INTEGER) - Number(b.sort_order ?? Number.MAX_SAFE_INTEGER))).map(t => taskRow(t, false, S.reorderTasks, removeLocal))
    : el('li', { class: 'muted', text: 'Nothing planned for this day yet.' }));
  const moveCarriedToToday = (task, row) => {
    try {
      const firstOrder = [...taskList.children]
        .filter(item => item.hasAttribute('data-task-order'))
        .reduce((min, item) => Math.min(min, Number(item.dataset.taskOrder)), 0);
      const topOrder = firstOrder - 1;
      queueTaskMutation('/api.php', { action: 'task_update', id: task.id, title: task.title, notes: task.notes,
        points: task.points_source === 'manual' ? task.points : null, task_date: S.date });
      d.carried = d.carried.filter(item => Number(item.id) !== Number(task.id));
      task.task_date = S.date;
      task.done = false;
      task.sort_order = topOrder;
      d.tasks.unshift(task);
      updateLegacyDayCache(S.date, cached => {
        cached.carried = (cached.carried || []).filter(item => Number(item.id) !== Number(task.id));
        cached.tasks = [task, ...(cached.tasks || []).filter(item => Number(item.id) !== Number(task.id))];
      });
      const carriedList = row.parentElement;
      const carriedSection = carriedList?.parentElement;
      const moved = taskRow(task, false, S.reorderTasks, removeLocal);
      row.remove();
      taskList.prepend(moved);
      if (carriedList && !carriedList.querySelector('li')) carriedSection?.remove();
      sortLegacyTaskRows(taskList);
      if (S.reorderTasks) enableTaskReordering(taskList, S.date);
    } catch (error) { toast(error.message || 'Task could not be moved to today.'); }
  };
  const preview = () => { const m = matchPoints(title.value); pts.placeholder = m == null ? 'pts' : `auto ${m}`; };
  title.addEventListener('input', () => { S.draft.title = title.value; preview(); });
  pts.addEventListener('input', () => { S.draft.pts = pts.value; });
  preview();

  sec.append(el('form', {
    class: 'row-form',
    onsubmit: async e => {
      e.preventDefault();
      const text = title.value.trim();
      if (!text) return;
      try {
        const localId = -Date.now();
        const firstOrder = [...taskList.children]
          .filter(item => item.hasAttribute('data-task-order'))
          .reduce((min, item) => Math.min(min, Number(item.dataset.taskOrder)), 0);
        const topOrder = firstOrder - 1;
        const points = pts.value === '' ? matchPoints(text) : Number(pts.value);
        const payload = await transformTextFields({ action: 'task_create', date: S.date, title: text,
          points: pts.value === '' ? null : Number(pts.value), local_task_id: localId }, encryptText);
        const mutationId = queueTaskMutation('/api.php', payload);
        const pending = { id: localId, title: text, notes: '', task_date: S.date, done: false,
          points, points_source: pts.value !== '' ? 'manual' : points !== null ? 'rule' : null,
          sort_order: topOrder, pending: true, _pendingMutationId: mutationId };
        d.tasks.unshift(pending);
        updateLegacyDayCache(S.date, cached => { cached.tasks = [pending, ...(cached.tasks || [])]; });
        taskList.querySelector('.muted')?.remove();
        taskList.prepend(taskRow(pending, false, S.reorderTasks, removeLocal));
        if (S.reorderTasks) enableTaskReordering(taskList, S.date);
        sortLegacyTaskRows(taskList);
        title.value = ''; pts.value = ''; S.draft.title = ''; S.draft.pts = '';
      } catch (error) { toast(error.message || 'That task could not be queued.'); }
    },
  }, title, pts, el('button', { class: 'primary', text: 'Add' })));

  sec.append(taskList);
  if (S.reorderTasks && d.tasks.length && !DEMO_MODE) enableTaskReordering(taskList, S.date);

  if (d.carried.length) {
    sec.append(el('h3', { text: 'Carried over' }), el('ul', { class: 'list' }, d.carried.map(t => taskRow(t, true, false, removeLocal, moveCarriedToToday))));
  }
  return sec;
}

function taskRow(t, carried, canReorder = false, onRemove = null, onToday = null) {
  const reorderable = canReorder && !carried && !t.done;
  const li = el('li', { class: `task-row${t.done ? ' done' : ''}` });
  if (!carried) li.dataset.taskOrder = String(Number.isFinite(Number(t.sort_order)) ? Number(t.sort_order) : Number.MAX_SAFE_INTEGER);
  if (reorderable) li.dataset.taskId = String(t.id);
  const cb = el('input', {
    type: 'checkbox', checked: pendingTaskDone('/api.php', { action: 'task_toggle', id: t.id }, t.done), 'aria-label': 'Done',
    onchange: () => { try {
      queueTaskCompletion('/api.php', { action: 'task_toggle', id: t.id, done: cb.checked, date: S.date });
      li.classList.toggle('done', cb.checked); t.done = cb.checked; sortLegacyTaskRows(li.parentElement);
      updateLegacyDayCache(S.date, cached => {
        const task = [...(cached.tasks || []), ...(cached.carried || [])].find(item => Number(item.id) === Number(t.id));
        if (task) { task.done = cb.checked; if (cb.checked) task.task_date = S.date; }
      });
    } catch (error) { cb.checked = !cb.checked; toast(error.message); } },
  });
  if (cb.checked) li.classList.add('done');
  const meta = [];
  if (t.points != null) meta.push(plural(t.points, 'pt') + (t.points_source === 'rule' ? ' · auto' : ''));
  if (carried) meta.push('from ' + fmtShort(t.task_date));
  const body = el('div', { class: 'body', onclick: DEMO_MODE || t.pending ? null : () => editTask(li, t) },
    el('div', { class: 'title', text: t.title }),
    meta.length ? el('div', { class: 'meta', text: meta.join(' · ') }) : null);
  const handle = reorderable ? el('button', {
    type: 'button', class: 'task-drag-handle', draggable: 'true',
    'aria-label': `Reorder ${t.title}; use the up and down arrow keys`, title: 'Hold and drag to reorder',
  }, el('span', { text: '⠿', 'aria-hidden': 'true' })) : null;
  if (handle) li.append(handle);
  li.append(cb, body);
  if (carried) {
    li.append(el('button', {
      class: 'link', text: 'Today',
      onclick: () => onToday ? onToday(t, li) : act({ action: 'task_update', id: t.id, title: t.title, notes: t.notes,
        points: t.points_source === 'manual' ? t.points : null, task_date: S.date }),
    }));
  }
  li.append(el('button', {
    class: 'del', 'aria-label': 'Delete', text: '×',
      onclick: () => {
        if (!confirm('Delete this task?')) return;
        try {
          if (t._pendingMutationId) cancelQueuedTaskMutation(t._pendingMutationId, t.id);
          else queueTaskMutation('/api.php', { action: 'task_delete', id: t.id });
          onRemove?.(t);
          const parent = li.parentElement;
          li.remove();
          if (parent && !parent.querySelector('li')) parent.append(el('li', { class: 'muted', text: 'Nothing planned for this day yet.' }));
        } catch (error) { toast(error.message || 'That change could not be queued.'); }
      },
  }));
  return li;
}

function sortLegacyTaskRows(list) {
  if (!list) return;
  const rows = [...list.children].filter(row => row.hasAttribute('data-task-order'));
  rows.sort((a, b) => Number(a.classList.contains('done')) - Number(b.classList.contains('done'))
    || Number(a.dataset.taskOrder) - Number(b.dataset.taskOrder));
  rows.forEach(row => list.append(row));
}

function enableTaskReordering(list, date) {
  const taskRows = () => [...list.querySelectorAll('li[data-task-id]:not(.done)')];
  const taskIds = () => taskRows().map(row => Number(row.dataset.taskId));
  const placeRowAtY = (moving, clientY) => {
    if (!moving) return;
    const rows = taskRows().filter(row => row !== moving);
    const before = rows.find(row => {
      const rect = row.getBoundingClientRect();
      return clientY < rect.top + rect.height / 2;
    });
    const anchor = before || list.querySelector('li.done');
    if (moving.nextElementSibling !== anchor) list.insertBefore(moving, anchor || null);
  };
  const saveOrder = before => {
    const ids = taskIds();
    if (ids.length === before.length && ids.every((id, i) => id === before[i])) return;
    taskRows().forEach((row, index) => { row.dataset.taskOrder = String(index); });
    queueTaskMutation('/api.php', { action: 'task_reorder', date, ids });
  };

  let mouseRow = null;
  let mouseStartOrder = [];
  let mouseDropped = false;
  const bindListEvents = list.dataset.reorderBound !== 'true';
  if (bindListEvents) {
  list.dataset.reorderBound = 'true';
  list.addEventListener('dragstart', event => {
    const handle = event.target.closest?.('.task-drag-handle');
    if (!handle) { event.preventDefault(); return; }
    mouseRow = handle.closest('li[data-task-id]');
    mouseStartOrder = taskIds();
    mouseDropped = false;
    mouseRow?.classList.add('dragging');
    if (event.dataTransfer) {
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', mouseRow?.dataset.taskId || '');
    }
  });
  list.addEventListener('dragover', event => {
    if (!mouseRow) return;
    event.preventDefault();
    if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
    placeRowAtY(mouseRow, event.clientY);
  });
  list.addEventListener('drop', event => {
    if (!mouseRow) return;
    event.preventDefault();
    mouseDropped = true;
    mouseRow.classList.remove('dragging');
    mouseRow = null;
    saveOrder(mouseStartOrder);
  });
  list.addEventListener('dragend', () => {
    if (mouseRow && !mouseDropped) {
      mouseRow.classList.remove('dragging');
      render();
    }
    mouseRow = null;
    mouseDropped = false;
  });
  }

  list.querySelectorAll('.task-drag-handle').forEach(handle => {
    if (handle.dataset.reorderReady === 'true') return;
    handle.dataset.reorderReady = 'true';
    let pointerId = null;
    let pressTimer = null;
    let movingRow = null;
    let startOrder = [];
    let startX = 0;
    let startY = 0;
    let touchDragging = false;
    const clearPress = () => { clearTimeout(pressTimer); pressTimer = null; };
    handle.addEventListener('keydown', event => {
      if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return;
      event.preventDefault();
      const rows = taskRows();
      const row = handle.closest('li[data-task-id]');
      const index = rows.indexOf(row);
      const target = rows[index + (event.key === 'ArrowUp' ? -1 : 1)];
      if (!target) return;
      const before = taskIds();
      const rect = target.getBoundingClientRect();
      placeRowAtY(row, event.key === 'ArrowUp' ? rect.top : rect.bottom);
      saveOrder(before);
      handle.focus();
    });
    const finishTouchDrag = event => {
      if (pointerId !== event.pointerId) return;
      clearPress();
      if (movingRow) {
        movingRow.classList.remove('dragging');
        handle.classList.remove('dragging');
        if (touchDragging) saveOrder(startOrder);
      }
      movingRow = null;
      pointerId = null;
      touchDragging = false;
    };

    handle.addEventListener('pointerdown', event => {
      if (event.pointerType === 'mouse' || event.button !== 0) return;
      event.preventDefault();
      pointerId = event.pointerId;
      startX = event.clientX;
      startY = event.clientY;
      startOrder = taskIds();
      movingRow = handle.closest('li[data-task-id]');
      touchDragging = false;
      try { handle.setPointerCapture(pointerId); } catch {}
      pressTimer = setTimeout(() => {
        if (!movingRow) return;
        touchDragging = true;
        movingRow.classList.add('dragging');
        handle.classList.add('dragging');
        if (navigator.vibrate) navigator.vibrate(12);
      }, 350);
    });
    handle.addEventListener('pointermove', event => {
      if (pointerId !== event.pointerId) return;
      if (!touchDragging) {
        if (Math.hypot(event.clientX - startX, event.clientY - startY) > 10) clearPress();
        return;
      }
      event.preventDefault();
      placeRowAtY(movingRow, event.clientY);
    });
    handle.addEventListener('pointerup', finishTouchDrag);
    handle.addEventListener('pointercancel', finishTouchDrag);
  });
}

function editTask(li, t) {
  const title = el('input', { value: t.title, maxlength: 255 });
  const pts = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 100, class: 'pts-in', placeholder: 'auto',
    value: t.points_source === 'manual' ? String(t.points) : '' });
  li.replaceChildren(el('form', {
    class: 'row-form edit',
    onsubmit: e => {
      e.preventDefault();
      act({ action: 'task_update', id: t.id, title: title.value, notes: t.notes, points: pts.value === '' ? null : Number(pts.value) });
    },
  }, title, pts,
    el('button', { class: 'primary', text: 'Save' }),
    el('button', { type: 'button', class: 'link', text: 'Cancel', onclick: () => render() })));
  title.focus();
}

function spendSection(d) {
  const sec = el('section', { class: 'card' }, el('h2', { text: 'Spending' }));
  const amount = el('input', { type: 'text', inputmode: 'decimal', class: 'amt-in', placeholder: '0.00', autocomplete: 'off', value: S.draft.amount, 'aria-label': 'Amount; prefix with two periods for a refund, for example ..6.10' });
  const reason = el('input', { placeholder: 'What for?', maxlength: 255, autocomplete: 'off', value: S.draft.reason, 'aria-label': 'Reason' });
  const chips = el('div', { class: 'chips' });
  const names = d.categories.map(c => c.name);

  const drawChips = () => {
    const q = reason.value.trim().toLowerCase();
    const isMatch = n => !!q && (n.toLowerCase().includes(q) || q.includes(n.toLowerCase()));
    const list = [...names];
    if (S.draft.cat && !names.includes(S.draft.cat)) list.push(S.draft.cat);   // brand-new category
    list.sort((a, b) => isMatch(b) - isMatch(a));                               // matches float to the front
    chips.replaceChildren(
      ...list.map(n => el('button', {
        type: 'button', text: n,
        class: 'chip' + (S.draft.cat === n ? ' sel' : '') + (isMatch(n) ? ' match' : ''),
        onclick: () => { S.draft.cat = S.draft.cat === n ? '' : n; drawChips(); },
      })),
      el('button', {
        type: 'button', class: 'chip new', text: '+ New',
        onclick: () => { const n = prompt('New category name'); if (n && n.trim()) { S.draft.cat = n.trim(); drawChips(); } },
      }));
  };
  amount.addEventListener('input', () => { S.draft.amount = amount.value; });
  reason.addEventListener('input', () => { S.draft.reason = reason.value; drawChips(); });
  drawChips();

  sec.append(el('form', {
    class: 'row-form',
    onsubmit: e => {
      e.preventDefault();
      if (!amount.value.trim()) { toast('Enter an amount'); return; }
      const enteredAmount = amount.value.trim();
      const signedAmount = enteredAmount.startsWith('..') ? `-${enteredAmount.slice(2)}` : enteredAmount;
      act({ action: 'expense_add', date: S.date, amount: signedAmount, description: reason.value, category: S.draft.cat },
          { then: () => { S.draft.amount = ''; S.draft.reason = ''; S.draft.cat = ''; } });
    },
  }, amount, reason, el('button', { class: 'primary', text: 'Add' })),
    el('p', { class: 'muted refund-hint', text: 'For a refund or return, prefix the amount with two periods, like ..6.10. A leading minus sign also works.' }), chips);

  if (d.expenses.length) {
    const list = el('ul', { class: 'list' });
    list.append(...d.expenses.map(e => {
      const row = el('li', {},
        el('div', { class: 'body' },
          el('div', { class: 'title', text: money(e.amount_cents) + (e.description ? ' · ' + e.description : '') }),
          e.category ? el('div', { class: 'meta', text: e.category }) : null),
        el('button', { class: 'del', 'aria-label': 'Delete', text: '×', onclick: async () => {
          if (!confirm('Delete this expense?')) return;
          const index = d.expenses.indexOf(e);
          d.expenses.splice(index, 1);
          updateLegacyExpenseCaches({ ...e, expense_date: d.date || S.date }, -1);
          row.remove();
          render();
          try {
            const result = await post({ action: 'expense_delete', id: e.id });
            if (result.queued) toast('Saved securely on this device. It will sync when you’re back online.');
          } catch (error) {
            d.expenses.splice(Math.max(0, index), 0, e);
            updateLegacyExpenseCaches({ ...e, expense_date: d.date || S.date }, 1);
            render();
            toast(error.message || 'Expense could not be deleted.');
          }
        } }));
      return row;
    }));
    sec.append(list);
  }
  return sec;
}

function goalMeta(g) {
  const completed = Number(g.completed_count ?? g.completed ?? 0);
  const target = Number(g.target_count ?? (g.repeats_daily ? 7 : 1));
  const daysDone = (g.completed_dates || []).map(fmtWeekday).join(', ');
  return `${g.category} · ${completed}/${target} this week${daysDone ? ` · ${daysDone}` : ''}`;
}

function goalFrequencySelect(targetCount = 1) {
  const frequency = el('select', { 'aria-label': 'Goal frequency' }, Array.from({ length: 7 }, (_, i) => {
    const count = i + 1;
    const label = count === 1 ? 'Once this week' : count === 7 ? 'Every day (7 times)' : `${count} times this week`;
    return el('option', { value: count, text: label });
  }));
  frequency.value = String(targetCount);
  return frequency;
}

function goalCheckItem(g) {
  const cb = el('input', {
    type: 'checkbox', checked: g.checked, 'aria-label': g.label,
    onchange: () => {
      const checked = cb.checked;
      try {
        queueTaskMutation('/api.php', { action: 'goal_check', id: g.id, date: S.date, checked },
          `/api.php|goal_check|${g.id}|${S.date}`);
        const dates = new Set(g.completed_dates || []);
        if (checked) dates.add(S.date); else dates.delete(S.date);
        g.completed_dates = [...dates].sort();
        g.completed_count = g.completed_dates.length;
        g.checked = checked;
        const row = cb.closest('li');
        row.classList.toggle('done', checked);
        row.querySelector('.meta').textContent = goalMeta(g);
        moveCompletedToBottom(row.parentElement);
        updateLegacyDayCache(S.date, cached => {
          const item = (cached.goals || []).find(goal => Number(goal.id) === Number(g.id));
          if (!item) return;
          item.checked = checked;
          const cachedDates = new Set(item.completed_dates || []);
          if (checked) cachedDates.add(S.date); else cachedDates.delete(S.date);
          item.completed_dates = [...cachedDates].sort();
          item.completed_count = item.completed_dates.length;
        });
      } catch (error) { cb.checked = !checked; toast(error.message || 'Goal check could not be saved.'); }
    },
  });
  const row = el('li', { class: g.checked ? 'done' : '' }, cb, el('div', { class: 'body' },
    el('div', { class: 'title', text: g.label }),
    el('div', { class: 'meta', text: goalMeta(g) })));
  return row;
}

function goalsSection(d) {
  const sec = el('section', { class: 'card goals-detail' }, el('h2', { text: 'Goals' }));
  if (!d.goals.length) sec.append(el('p', { class: 'muted', text: 'No goals planned for today. Add goals in Plan.' }));
  else sec.append(el('ul', { class: 'list' }, d.goals.slice().sort((a, b) => Number(!!a.checked) - Number(!!b.checked)).map(goalCheckItem)));
  return sec;
}

// ---------- WEEK ----------
async function renderWeek(epoch) {
  if (!DEMO_MODE && typeof renderModulePlanScreen === 'function') {
    leaveOverviewMode();
    return renderModulePlanScreen(epoch);
  }
  const d = await get({ view: 'week', date: S.date, today: today() });
  if (!renderIsCurrent(epoch, 'week')) return;
  const w = d.week;
  if (S.weekModule) {
    const module = S.weekModule;
    const custom = module.startsWith('cm-') ? (d.custom_modules || []).find(m => `cm-${m.id}` === module) : null;
    if (module.startsWith('cm-') && !custom) { S.weekModule = null; return renderWeek(epoch); }
    if (custom) {
      showModuleScreen('week', module, custom.name, `${fmtShort(w.week_start)} – ${fmtShort(w.week_end)}`, simpleListSection(custom, 'plan', true),
        () => dateNav(`${fmtShort(w.week_start)} – ${fmtShort(w.week_end)}`, () => shift(-7), () => shift(7), goToday));
      return;
    }
    const content = module === 'goals' ? weekGoalsSection(d)
      : module === 'budget' ? budgetPlanningSection(d)
      : module === 'assignments' ? lmsPlanningSection(d)
      : pointsPlanningSection(d);
    showModuleScreen('week', module, module === 'goals' ? 'Goal planning' : module === 'budget' ? 'Budget planning' : module === 'points' ? (w.lms_combine_points ? 'Points planning' : 'Task points planning') : module === 'assignments' ? 'LMS assignments' : 'Spending by category',
      `${fmtShort(w.week_start)} – ${fmtShort(w.week_end)}`, content,
      () => dateNav(`${fmtShort(w.week_start)} – ${fmtShort(w.week_end)}`, () => shift(-7), () => shift(7), goToday));
    return;
  }
  leaveOverviewMode();
  const range = `${fmtShort(w.week_start)} – ${fmtShort(w.week_end)}`;
  const isCurrentWeek = w.week_start === d.current_week_start;
  const heading = isCurrentWeek
    ? viewHeading(`This Week, ${range}`)
    : viewHeading('Plan', range, () => shift(-7), () => shift(7), goToday);
  const weekControls = isCurrentWeek ? weekSwitch(() => shift(-7), () => shift(7)) : null;
  const customModules = d.custom_modules || [];
  const customById = key => customModules.find(m => `cm-${m.id}` === key);
  const planModuleKeys = ['points', 'budget', 'goals', ...(d.lms_enabled ? ['assignments'] : []), ...customModules.map(m => `cm-${m.id}`)];
  const planOrder = orderedModuleKeys(S.planModuleOrder, planModuleKeys);
  const planSection = key => key === 'points' ? pointsPlanningSection(d)
    : key === 'budget' ? budgetPlanningSection(d)
    : key === 'goals' ? weekGoalsSection(d)
    : key === 'assignments' ? lmsPlanningSection(d)
    : customById(key) ? simpleListSection(customById(key), 'plan') : null;
  const planPieces = planOrder.map(key => {
    const kind = key.startsWith('cm-') ? 'custom' : key === 'assignments' ? 'assignments' : key;
    const layout = moduleLayout('plan', key) === 'list' ? 'list' : 'card';
    return el('section', { class: `preview-module preview-layout-${layout} module-kind-${kind}`,
      'data-module-key': `week-${key}` }, planSection(key));
  }).filter(Boolean);
  replaceContent(heading, weekControls, weekProgressSection(w),
    el('div', { class: 'plan-preview-grid' }, planPieces));
}

function weekProgressSection(w) {
  const pointsTarget = w.points_goal ?? w.planned_points;
  const pointsName = w.lms_combine_points ? 'Combined points' : 'Task points';
  const pointsDescription = w.points_goal != null
    ? `${w.done_points} of ${w.points_goal} ${w.lms_combine_points ? 'points' : 'task points'} completed`
    : w.planned_points > 0
      ? `${w.done_points} of ${w.planned_points} planned ${w.lms_combine_points ? 'points' : 'task points'} completed`
      : `${w.done_points} ${w.lms_combine_points ? 'points' : 'task points'} completed · no points planned`;
  const pointsProgress = el('progress', {
    max: Math.max(pointsTarget, 1), value: pointsTarget > 0 ? Math.min(w.done_points, pointsTarget) : 0,
    'aria-label': `Points progress: ${pointsDescription}`,
  });
  const budgetSet = w.budget_cents != null;
  const spendingDescription = budgetSet
    ? w.spent_cents > w.budget_cents
      ? `${money(w.spent_cents)} net spent · ${money(w.spent_cents - w.budget_cents)} over budget`
      : `${money(w.spent_cents)} net of ${money(w.budget_cents)} budget`
    : `${money(w.spent_cents)} net spent · no weekly budget set`;
  const spendingProgress = el('progress', {
    max: budgetSet ? Math.max(w.budget_cents, 1) : 1,
    value: budgetSet ? Math.max(0, Math.min(w.spent_cents, w.budget_cents)) : 0,
    'aria-label': `Weekly spending progress: ${spendingDescription}`,
  });
  return el('section', { class: 'week-progress', 'aria-label': 'Progress for this week' },
    el('div', { class: 'week-progress-item week-progress-points' },
    el('div', { class: 'week-progress-label' }, el('strong', { text: pointsName }), el('span', { text: pointsDescription })),
      pointsProgress),
    el('div', { class: 'week-progress-item week-progress-spending' },
      el('div', { class: 'week-progress-label' }, el('strong', { text: 'Net spending' }), el('span', { text: spendingDescription })),
      spendingProgress));
}

function budgetPlanningSection(d) {
  const w = d.week;
  const budget = el('input', { type: 'text', inputmode: 'decimal', placeholder: 'e.g. 250', value: w.budget_cents == null ? '' : (w.budget_cents / 100).toFixed(2), 'aria-label': `Weekly budget in ${CURRENCY}` });
  const prog = el('div', { class: 'progress-block' });
  if (w.budget_cents != null) {
    const left = w.budget_cents - w.spent_cents;
    prog.append(el('progress', { max: Math.max(w.budget_cents, 1), value: Math.max(0, Math.min(w.spent_cents, w.budget_cents)), 'aria-label': 'Weekly budget used' }),
      el('p', { class: left < 0 ? 'bad' : 'muted', text: left >= 0 ? `${money(w.spent_cents)} net spent · ${money(left)} left` : `${money(w.spent_cents)} net spent · ${money(-left)} over` }));
  } else prog.append(el('p', { class: 'muted', text: `${money(w.spent_cents)} net spent (no weekly budget set)` }));
  return el('section', { class: 'module-detail-card budget-detail' },
    el('h2', { text: 'Budget for the week' }),
    el('label', { class: 'field' }, `Weekly budget (${CURRENCY})`, budget),
    el('button', { class: 'primary', text: 'Save budget', onclick: () => act({ action: 'week_save', date: S.date, budget: budget.value }, { then: () => toast('Saved') }) }),
    prog);
}

function pointsPlanningSection(d) {
  const w = d.week;
  const pointsGoal = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 1000, placeholder: 'e.g. 20', value: w.points_goal == null ? '' : String(w.points_goal), 'aria-label': 'Points goal for the week' });
  const target = w.points_goal ?? Math.max(w.planned_points, 1);
  const pointType = w.lms_combine_points ? 'combined points' : 'task points';
  return el('section', { class: 'module-detail-card points-detail' },
    el('h2', { text: w.lms_combine_points ? 'Weekly points plan' : 'Weekly task-points plan' }),
    el('p', { class: 'muted', text: w.lms_combine_points ? 'This Agile / Scrum target includes completed and planned LMS assignment points.' : 'Plan task points separately from your budget. Points are part of your Agile / Scrum planning.' }),
    el('label', { class: 'field' }, 'Points goal for the week', pointsGoal),
    el('button', { class: 'primary', text: 'Save points plan', onclick: () => act({ action: 'points_save', date: S.date, points_goal: pointsGoal.value === '' ? null : Number(pointsGoal.value) }, { then: () => toast('Points plan saved') }) }),
    el('progress', { max: Math.max(target, 1), value: Math.min(w.done_points, Math.max(target, 1)), 'aria-label': 'Points progress' }),
    el('p', { class: 'summary', text: `${w.done_points} ${pointType} completed · ${w.planned_points} planned` + (w.points_goal != null ? ` · target ${w.points_goal}` : '') }));
}

function svgNode(name, attrs = {}, text = null) {
  const n = document.createElementNS('http://www.w3.org/2000/svg', name);
  for (const [key, value] of Object.entries(attrs)) n.setAttribute(key, String(value));
  if (text != null) n.textContent = text;
  return n;
}

function lineChart(rows, metric, opts = {}) {
  const idKey = opts.idKey || metric;
  const showGoal = !opts.noGoal && rows.some(r => r.goal != null)
    && (opts.showGoal === true || (metric === 'points' && S.dataGroup !== 'week'));
  const secondaryRows = Array.isArray(opts.secondaryRows) ? opts.secondaryRows : [];
  const values = rows.map(r => r.value).concat(secondaryRows.map(r => r.value), showGoal ? rows.map(r => r.goal ?? 0) : []);
  const minValue = metric === 'spending' ? Math.min(0, ...values) : 0;
  const maxValue = Math.max(0, ...values);
  const scaleValue = Math.max(1, Math.abs(minValue), maxValue);
  const magnitude = 10 ** Math.floor(Math.log10(scaleValue));
  const scaled = scaleValue / magnitude;
  const step = (scaled <= 1 ? 1 : scaled <= 2 ? 2 : scaled <= 5 ? 5 : 10) * magnitude;
  const axisMin = minValue < 0 ? -Math.max(step, Math.ceil(Math.abs(minValue) / step) * step) : 0;
  const axisMax = maxValue > 0 ? Math.max(step, Math.ceil(maxValue / step) * step) : 0;
  const W = 360, H = 230, left = 54, right = 14, top = 16, bottom = 38;
  const plotW = W - left - right, plotH = H - top - bottom;
  const axisRange = Math.max(1, axisMax - axisMin);
  const valueY = value => top + plotH - ((value - axisMin) / axisRange) * plotH;
  const svg = svgNode('svg', { viewBox: `0 0 ${W} ${H}`, role: 'img', 'aria-labelledby': `${idKey}-chart-title ${idKey}-chart-desc`, class: `points-chart line-chart line-chart-${metric}` });
  const metricName = opts.metricName || (metric === 'points' ? 'completed task points' : 'net spending');
  const yText = v => metric === 'points' ? String(Math.round(v)) : `${v < 0 ? '-$' : '$'}${(Math.abs(v) / 100).toLocaleString(undefined, { maximumFractionDigits: 0 })}`;
  const displayValue = row => opts.unit ? `${row.value} ${row.value === 1 ? opts.unit : opts.unit + 's'}` : metric === 'points' ? `${row.value} ${row.value === 1 ? 'point' : 'points'}` : money(row.value);
  svg.append(svgNode('title', { id: `${idKey}-chart-title` }, `${metricName} over time`));
  svg.append(svgNode('desc', { id: `${idKey}-chart-desc` }, `A line chart of ${metricName} for the selected date range${secondaryRows.length ? ' with imported assignment points shown as a second line' : ''}${showGoal ? ` with the ${opts.goalLabel || (metric === 'points' ? 'weekly points goal' : 'budget goal')} shown as a dashed line` : ''}.`));

  const ticks = axisMin < 0 ? [axisMin, Math.round(axisMin / 2), 0, Math.round(axisMax / 2), axisMax] : [0, Math.ceil(axisMax / 2), axisMax];
  [...new Set(ticks)].forEach(v => {
    const y = valueY(v);
    svg.append(svgNode('line', { x1: left, y1: y, x2: W - right, y2: y, class: 'chart-gridline' }));
    svg.append(svgNode('text', { x: left - 8, y: y + 4, 'text-anchor': 'end', class: 'chart-axis-label' }, yText(v)));
  });
  const coords = rows.map((row, i) => ({
    row,
    x: left + (rows.length <= 1 ? plotW / 2 : i * plotW / (rows.length - 1)),
    y: valueY(row.value),
  }));
  svg.append(svgNode('text', { x: 13, y: top + plotH / 2, transform: `rotate(-90 13 ${top + plotH / 2})`, class: 'chart-axis-title' }, opts.axisTitle || (metric === 'points' ? 'Task points' : 'Amount')));
  if (coords.length) svg.append(svgNode('path', { d: coords.map((p, i) => `${i ? 'L' : 'M'} ${p.x} ${p.y}`).join(' '), class: `chart-line chart-line-${metric}`, fill: 'none' }));
  if (secondaryRows.length === rows.length) {
    const secondaryCoords = secondaryRows.map((row, i) => ({ row, x: left + (rows.length <= 1 ? plotW / 2 : i * plotW / (rows.length - 1)), y: valueY(row.value) }));
    svg.append(svgNode('path', { d: secondaryCoords.map((point, i) => `${i ? 'L' : 'M'} ${point.x} ${point.y}`).join(' '), class: 'chart-line chart-line-assignments', fill: 'none' }));
    secondaryCoords.forEach(point => {
      const circle = svgNode('circle', { cx: point.x, cy: point.y, r: 4, class: 'chart-point chart-point-assignments' });
      circle.append(svgNode('title', {}, `${point.row.label}: ${point.row.value} assignment points due`));
      svg.append(circle);
    });
  }
  if (showGoal) {
    let path = '', open = false;
    rows.forEach((row, i) => {
      if (row.goal == null) { open = false; return; }
      const x = left + (rows.length <= 1 ? plotW / 2 : i * plotW / (rows.length - 1));
      const y = valueY(row.goal);
      path += `${open ? ' L' : ' M'} ${x} ${y}`;
      open = true;
    });
    if (path) svg.append(svgNode('path', { d: path, class: 'chart-line chart-line-goal', fill: 'none' }));
    rows.forEach((row, i) => {
      if (row.goal == null) return;
      const x = left + (rows.length <= 1 ? plotW / 2 : i * plotW / (rows.length - 1));
      const y = valueY(row.goal);
      const marker = svgNode('circle', { cx: x, cy: y, r: 3.5, class: 'chart-point chart-point-goal' });
      marker.append(svgNode('title', {}, `${row.label}: ${opts.goalLabel || 'goal'} ${displayValue({ value: row.goal })}`));
      svg.append(marker);
    });
  }
  coords.forEach(p => {
    const circle = svgNode('circle', { cx: p.x, cy: p.y, r: 4.5, class: `chart-point chart-point-${metric}` });
    circle.append(svgNode('title', {}, `${p.row.label}: ${displayValue(p.row)}`));
    svg.append(circle);
    svg.append(svgNode('text', { x: p.x, y: H - 18, 'text-anchor': 'middle', class: 'chart-x-label' }, p.row.axis_label || p.row.label));
  });
  return svg;
}

function chartPeriodControl() {
  return el('section', { class: 'data-period-card' },
    el('strong', { text: 'Period' }),
    el('div', { class: 'seg chart-period' }, [['week', 'This week'], ['4weeks', 'Last 4 weeks'], ['month', 'This month']].map(([group, label]) => el('button', {
      type: 'button', class: S.dataGroup === group ? 'on' : '', text: label,
      'aria-pressed': S.dataGroup === group ? 'true' : 'false',
      onclick: () => { S.dataGroup = group; S.date = today(); render(); },
    }))));
}

function lineChartSection(rows, metric, opts = {}) {
  const points = metric === 'points';
  const combined = points && !!opts.combined;
  const hasAssignments = points && Array.isArray(opts.secondaryRows) && opts.secondaryRows.length === rows.length;
  const showGoal = rows.some(r => r.goal != null) && (points ? S.dataGroup !== 'week' : opts.showGoal === true);
  const title = points ? (combined ? 'Combined points over time' : hasAssignments ? 'Task and assignment points over time' : 'Task points over time')
    : (opts.title || 'Net spending over time');
  const summary = points
    ? (combined ? (S.dataGroup === 'week' ? 'Task and LMS assignment points completed each day.' : 'Task and LMS assignment points completed each week.') : hasAssignments ? (S.dataGroup === 'week' ? 'Task points completed each day and imported assignment points by due date.' : 'Task points completed and imported assignment points by due week.') : S.dataGroup === 'week' ? 'Daily totals for the selected week.' : S.dataGroup === '4weeks' ? `Weekly totals for the selected four-week period${showGoal ? ', with weekly points goals shown as a dashed line.' : '.'}` : `Weekly totals within the selected month${showGoal ? ', with weekly points goals shown as a dashed line.' : '.'}`)
    : (opts.summary || (S.dataGroup === 'week' ? 'Daily net totals for the selected week; refunds reduce spending.' : S.dataGroup === '4weeks' ? 'Weekly net totals for the selected four-week period; refunds reduce spending.' : 'Weekly net totals within the selected month; refunds reduce spending.'));
  const pointsLabel = combined ? 'Combined points' : 'Task points';
  const valueLabel = points ? `${pointsLabel} completed` : opts.budgetName ? 'Spending' : 'Net spending';
  const tableHead = el('tr', {}, el('th', { scope: 'col', text: S.dataGroup === 'week' ? 'Day' : 'Week' }), el('th', { scope: 'col', text: valueLabel }));
  if (hasAssignments) tableHead.append(el('th', { scope: 'col', text: 'Assignment points due' }));
  if (showGoal) tableHead.append(el('th', { scope: 'col', text: opts.goalLabel || (points ? 'Weekly goal' : 'Budget goal pace') }));
  const tableRows = rows.map(r => {
    const row = el('tr', {}, el('th', { scope: 'row', text: r.label }), el('td', { text: points ? `${r.value}` : money(r.value) }));
    if (hasAssignments) row.append(el('td', { text: String(opts.secondaryRows[rows.indexOf(r)].value) }));
    if (showGoal) row.append(el('td', { text: r.goal == null ? '—' : String(r.goal) }));
    return row;
  });
  return el('section', { class: `data-chart-card ${points ? 'points-data-card' : 'spending-data-card'}` },
    el('h2', { text: title }),
    el('p', { class: 'muted', text: summary }),
    (showGoal || hasAssignments) ? el('div', { class: 'chart-legend' },
      el('span', { class: 'chart-legend-item' }, el('i', { class: `chart-legend-swatch ${points ? 'points-swatch' : 'spending-swatch'}` }), points ? (combined ? 'Completed task and assignment points' : 'Completed task points') : (opts.budgetName ? 'Spending' : 'Net spending')),
      hasAssignments ? el('span', { class: 'chart-legend-item' }, el('i', { class: 'chart-legend-swatch assignment-swatch' }), 'Assignment points by due date') : null,
      showGoal ? el('span', { class: 'chart-legend-item' }, el('i', { class: `chart-legend-swatch ${points ? 'goal-swatch' : 'budget-goal-swatch'}` }), opts.goalLabel || (points ? 'Weekly goal' : 'Budget goal pace')) : null) : null,
    el('div', { class: 'points-chart-scroll' }, lineChart(rows, metric, { secondaryRows: hasAssignments ? opts.secondaryRows : [], metricName: opts.budgetName ? `${opts.budgetName} spending` : combined ? 'completed task and assignment points' : hasAssignments ? 'completed task points and assignment points due' : undefined, axisTitle: points ? (combined || hasAssignments ? 'Points' : 'Task points') : 'Amount', showGoal, goalLabel: opts.goalLabel })),
    inlinePanel('View values', el('table', {}, el('caption', { text: title }),
      el('thead', {}, tableHead), el('tbody', {}, tableRows)),
      { className: 'chart-data-details', closeLabel: 'Hide values' }));
}

function dataProgressSection(d) {
  const pointTarget = d.period_points_goal;
  const pointsDescription = pointTarget == null
    ? `${d.period_points} ${d.lms_combine_points ? 'combined points' : 'task points'} completed · no points plan set for this period`
    : `${d.period_points} of ${pointTarget} planned ${d.lms_combine_points ? 'combined points' : 'task points'} completed`;
  const budgetBars = (d.budget_series || []).map(budget => {
    const spent = budget.series.reduce((sum, row) => sum + Number(row.value || 0), 0);
    const target = budget.series.reduce((sum, row) => sum + Number(row.goal || 0), 0);
    const description = `${money(spent)} spent of ${money(target)} budget goal`;
    return el('div', { class: 'week-progress-item week-progress-spending' },
      el('div', { class: 'week-progress-label' }, el('strong', { text: budget.name }), el('span', { text: description })),
      el('progress', { max: Math.max(target, 1), value: Math.max(0, Math.min(spent, target)), 'aria-label': `${budget.name}: ${description}` }));
  });
  return el('section', { class: 'week-progress data-progress', 'aria-label': 'Progress for this period' },
    el('div', { class: 'week-progress-item week-progress-points' },
      el('div', { class: 'week-progress-label' }, el('strong', { text: d.lms_combine_points ? 'Combined points' : 'Task points' }), el('span', { text: pointsDescription })),
      el('progress', { max: pointTarget == null ? 1 : Math.max(pointTarget, 1), value: pointTarget == null ? 0 : Math.min(d.period_points, pointTarget), 'aria-label': `Points progress: ${pointsDescription}` })),
    ...budgetBars);
}

async function renderData(epoch) {
  if (!DEMO_MODE && typeof renderModuleDataScreen === 'function') {
    leaveOverviewMode();
    return renderModuleDataScreen(epoch);
  }
  const d = await get({ view: 'data', date: S.date, today: today(), group: S.dataGroup });
  if (!renderIsCurrent(epoch, 'data')) return;
  leaveOverviewMode();
  const pointsChart = lineChartSection(d.points_chart, 'points', d.lms_combine_points
    ? { combined: true }
    : d.lms_enabled ? { secondaryRows: d.assignment_points_chart || [] } : {});
  const budgetCharts = (d.budget_series || []).map(budget => lineChartSection(budget.series, 'spending', {
    showGoal: true, budgetName: budget.name, title: `${budget.name} budget`,
    summary: 'Spending compared with this budget’s goal pace.', goalLabel: 'Budget goal pace',
  }));
  const isCurrentPeriod = S.dataGroup === 'month'
    ? S.date.slice(0, 7) === today().slice(0, 7)
    : d.selected_week_start === d.current_week_start;
  const periodTitle = S.dataGroup === 'week' ? 'This Week' : S.dataGroup === '4weeks' ? 'Last 4 Weeks' : 'This Month';
  const previous = () => S.dataGroup === 'month' ? shiftMonth(-1) : shift(S.dataGroup === '4weeks' ? -28 : -7);
  const next = () => S.dataGroup === 'month' ? shiftMonth(1) : shift(S.dataGroup === '4weeks' ? 28 : 7);
  const heading = viewHeading(isCurrentPeriod ? periodTitle : 'Data', d.range_label, previous, next, isCurrentPeriod ? null : goToday);
  const customCharts = (d.custom_modules || []).map(customDataSection);
  replaceContent(
    heading,
    chartPeriodControl(),
    dataProgressSection(d),
    el('div', { class: 'data-charts' }, pointsChart, ...budgetCharts),
    spendingCategoriesSection(d),
    goalProgressSection(d.goal_progress || []),
    ...(customCharts.length ? [el('div', { class: 'custom-data-charts' }, ...customCharts)] : []));
}

function weekGoalsSection(d) {
  const goals = el('section', { class: 'module-detail-card goals-detail' }, el('h2', { text: 'Goals for this week' }));
  if (d.goals.length) {
    goals.append(el('ul', { class: 'list' }, d.goals.map(g => {
      const li = el('li', {},
        el('div', { class: 'body' }, el('div', { class: 'title', text: g.label }), el('div', { class: 'meta', text: goalMeta(g) })),
        el('button', { class: 'link', text: 'Edit', 'aria-label': 'Edit ' + g.label, onclick: () => editGoalPlan(li, g, d) }),
        el('button', { class: 'del', 'aria-label': 'Remove ' + g.label, text: '×', onclick: () => { if (confirm(`Remove “${g.label}” from this week?`)) act({ action: 'goal_remove', id: g.id }); } }));
      return li;
    })));
  } else goals.append(el('p', { class: 'muted', text: 'No goals planned for this week yet.' }));
  if (S.addingGoal) {
    if (d.goal_types.length) {
      const title = el('input', { placeholder: 'Specific goal, e.g. Read scriptures', maxlength: 255, 'aria-label': 'Goal title' });
      const category = el('select', { 'aria-label': 'Goal category' }, d.goal_types.map(t => el('option', { value: t.key, text: t.label })));
      const frequency = goalFrequencySelect();
      goals.append(el('form', { class: 'goal-plan-form', onsubmit: e => {
        e.preventDefault();
        if (title.value.trim()) act({ action: 'goal_add', date: S.date, title: title.value.trim(), category: category.value, target_count: Number(frequency.value) });
      } }, title, category, el('label', { class: 'field' }, 'Goal frequency', frequency),
        el('button', { class: 'primary', text: 'Add goal' }),
        el('button', { class: 'link', type: 'button', text: 'Done', onclick: () => { S.addingGoal = false; render(); } })));
    } else goals.append(el('p', { class: 'muted', text: 'Add a goal category in Settings before planning goals.' }));
  } else goals.append(el('button', { class: 'plus', text: '＋ Add goal', onclick: () => { S.addingGoal = true; render(); } }));
  return goals;
}

function editGoalPlan(li, g, d) {
  if (!d.goal_types.length) { toast('Add a goal category in Settings first'); return; }
  const title = el('input', { value: g.label, maxlength: 255, 'aria-label': 'Goal title' });
  const category = el('select', { 'aria-label': 'Goal category' }, d.goal_types.map(t => el('option', { value: t.key, text: t.label })));
  category.value = d.goal_types.some(t => t.key === g.type) ? g.type : d.goal_types[0].key;
  const frequency = goalFrequencySelect(g.target_count ?? (g.repeats_daily ? 7 : 1));
  li.replaceChildren(el('form', { class: 'goal-plan-form', onsubmit: e => {
    e.preventDefault();
    if (title.value.trim()) act({ action: 'goal_update', id: g.id, title: title.value.trim(), category: category.value, target_count: Number(frequency.value) });
  } }, title, category, el('label', { class: 'field' }, 'Goal frequency', frequency),
    el('button', { class: 'primary', text: 'Save' }),
    el('button', { class: 'link', type: 'button', text: 'Cancel', onclick: () => render() })));
  title.focus();
}

function customDataSection(m) {
  const days = m.days_in_period;
  const sec = el('section', { class: 'data-chart-card custom-data-card' },
    el('h2', { text: m.removed ? `${m.name} (removed)` : m.name }),
    el('p', { class: 'muted', text: `${plural(m.total_checks, 'check-in')}${m.total_points ? ` · ${plural(m.total_points, 'pt')} earned` : ''} in this period.` }));
  if (days) {
    sec.append(el('div', { class: 'goal-progress-list' }, m.items.map(i => {
      const pct = Math.min(100, Math.round(i.days_checked / days * 100));
      const label = `${i.label}: checked ${i.days_checked} of ${days} days (${pct}%)`;
      return el('div', { class: 'goal-progress-row' },
        el('div', { class: 'goal-progress-label' },
          el('strong', { text: i.removed ? `${i.label} (removed)` : i.label }),
          el('span', { text: `${i.days_checked} / ${days} days · ${pct}%` })),
        el('progress', { max: Math.max(1, days), value: Math.min(i.days_checked, days), 'aria-label': label }));
    })));
  } else {
    sec.append(el('p', { class: 'muted', text: 'This period has not started yet.' }));
  }
  if (m.total_checks) {
    const key = `custom-${m.id}`;
    sec.append(el('h3', { text: 'Check-ins over time' }),
      el('div', { class: 'points-chart-scroll' }, lineChart(m.series, 'points', { idKey: key, metricName: `${m.name} check-ins`, axisTitle: 'Check-ins', unit: 'check-in', noGoal: true })),
      inlinePanel('View values', el('table', {}, el('caption', { text: `${m.name} check-ins` }),
          el('thead', {}, el('tr', {}, el('th', { scope: 'col', text: S.dataGroup === 'week' ? 'Day' : 'Week' }), el('th', { scope: 'col', text: 'Check-ins' }), el('th', { scope: 'col', text: 'Points' }))),
          el('tbody', {}, m.series.map(r => el('tr', {}, el('th', { scope: 'row', text: r.label }), el('td', { text: String(r.value) }), el('td', { text: String(r.points) }))))),
        { className: 'chart-data-details', closeLabel: 'Hide values' }));
  } else if (days) {
    sec.append(el('p', { class: 'muted', text: 'No check-ins in this period.' }));
  }
  if (m.details.length) {
    sec.append(inlinePanel(`View notes (${m.details.length})`, el('ul', { class: 'list' }, m.details.map(n => el('li', {},
        el('div', { class: 'body' },
          el('div', { class: 'meta', text: `${fmtDay(n.date)} · ${n.item}` }),
          el('div', { class: 'cm-note-text', text: n.detail }))))),
      { className: 'chart-data-details cm-notes', closeLabel: 'Hide notes' }));
  }
  return sec;
}

function goalProgressSection(rows) {
  const section = el('section', { class: 'data-chart-card goal-progress-card' },
    el('h2', { text: 'Goal progress' }),
    el('p', { class: 'muted', text: 'Completed goal check-ins by category for this period.' }));
  if (!rows.length) {
    section.append(el('p', { class: 'muted', text: 'No goals were planned during this period.' }));
    return section;
  }
  section.append(el('div', { class: 'goal-progress-list' }, rows.map(row => {
    const pct = row.planned ? Math.round(row.completed / row.planned * 100) : 0;
    const label = `${row.category}: ${row.completed} of ${row.planned} check-ins completed (${pct}%)`;
    return el('div', { class: 'goal-progress-row' },
      el('div', { class: 'goal-progress-label' },
        el('strong', { text: row.category }),
        el('span', { text: `${row.completed} / ${row.planned} · ${pct}%` })),
      el('progress', { max: Math.max(1, row.planned), value: Math.min(row.completed, row.planned), 'aria-label': label }));
  })));
  return section;
}

const PIE_COLORS = ['#11a99b', '#258fdb', '#8067d8', '#df7aa7', '#e39b32', '#71ac45', '#22aebf', '#bd79d7'];
const FALL_PIE_COLORS = ['#bd4936', '#e16b35', '#f0ad3f', '#8d5a3b', '#d98a52', '#9d332d', '#ed9465', '#b77b2b'];
const MINIMAL_PIE_COLORS = ['#4b5563', '#7b8794', '#a0aab4', '#2f3640', '#9ca3af', '#6b7280', '#c3c9d1', '#515b67'];
const EINK_PIE_COLORS = ['#111', '#333', '#555', '#777', '#999', '#bbb', '#ddd', '#eee'];
function pieSlicePath(startAngle, endAngle, radius = 98, center = 110) {
  const point = angle => {
    const radians = (angle - 90) * Math.PI / 180;
    return [center + radius * Math.cos(radians), center + radius * Math.sin(radians)];
  };
  const [x1, y1] = point(startAngle);
  const [x2, y2] = point(endAngle);
  const largeArc = endAngle - startAngle > 180 ? 1 : 0;
  return `M ${center} ${center} L ${x1} ${y1} A ${radius} ${radius} 0 ${largeArc} 1 ${x2} ${y2} Z`;
}

function spendingCategoriesSection(d) {
  const categories = d.by_category || [];
  const rows = categories.filter(category => category.cents > 0);
  const total = rows.reduce((sum, category) => sum + category.cents, 0);
  const refundRows = categories.filter(category => category.refunds_cents > 0);
  const refundTotal = refundRows.reduce((sum, category) => sum + category.refunds_cents, 0);
  const netTotal = categories.reduce((sum, category) => sum + category.net_cents, 0);
  const pieColors = getEinkDisplay() ? EINK_PIE_COLORS : getPalette() === 'fall' ? FALL_PIE_COLORS : getPalette() === 'minimal' ? MINIMAL_PIE_COLORS : PIE_COLORS;
  const section = el('section', { class: 'data-chart-card spending-category-card' },
    el('h2', { text: 'Spending by category' }),
    el('p', { class: 'muted', text: `Purchases: ${money(total)} · refunds: ${money(-refundTotal)} · net spending: ${money(netTotal)}. The pie shows purchase shares.` }));
  if (!total) {
    section.append(el('p', { class: 'muted', text: refundTotal ? 'No purchases to chart for this period.' : 'No spending logged in this period.' }));
  } else {
    const categorySummary = rows.map(category => `${category.category}: ${money(category.cents)}, ${(category.cents / total * 100).toFixed(1)}%`).join('; ');
    const pieLabel = `Purchases by category, total ${money(total)}. ${categorySummary}`;
    const svg = svgNode('svg', { viewBox: '0 0 220 220', class: 'spending-pie', role: 'img', 'aria-label': pieLabel });
    svg.append(svgNode('title', {}, pieLabel));
    if (rows.length === 1) {
      const circle = svgNode('circle', { cx: 110, cy: 110, r: 98, fill: pieColors[0] });
      circle.append(svgNode('title', {}, categorySummary));
      svg.append(circle);
    } else {
      let angle = 0;
      rows.forEach((category, index) => {
        const nextAngle = angle + category.cents / total * 360;
        const path = svgNode('path', { d: pieSlicePath(angle, nextAngle), fill: pieColors[index % pieColors.length], stroke: 'var(--card)', 'stroke-width': 2 });
        path.append(svgNode('title', {}, `${category.category}: ${money(category.cents)} (${(category.cents / total * 100).toFixed(1)}%)`));
        svg.append(path);
        angle = nextAngle;
      });
    }
    const legend = el('ul', { class: 'pie-legend' }, rows.map((category, index) => {
      const pct = category.cents / total * 100;
      const percent = `${pct.toFixed(1).replace(/\.0$/, '')}%`;
      const marker = svgNode('svg', { viewBox: '0 0 12 12', class: 'pie-legend-mark', 'aria-hidden': 'true' });
      marker.append(svgNode('circle', { cx: 6, cy: 6, r: 5, fill: pieColors[index % pieColors.length] }));
      return el('li', {},
        el('span', { class: 'pie-legend-label' }, marker, el('span', { text: category.category })),
        el('span', { class: 'pie-legend-value', text: `${money(category.cents)} · ${percent}` }));
    }));
    section.append(el('div', { class: 'spending-pie-layout' }, svg, legend));
  }

  if (refundRows.length) {
    section.append(el('h3', { text: 'Refunds by category' }),
      el('ul', { class: 'category-totals refund-categories' },
        refundRows.map(category => el('li', {},
          el('span', { text: category.category }),
          el('strong', { text: money(-category.refunds_cents) })))));
  }
  return section;
}

// ---------- SETTINGS ----------
function customModulesSettings(s) {
  const name = el('input', { placeholder: 'New module name, e.g. Mental health', maxlength: 80, autocomplete: 'off', 'aria-label': 'Module name' });
  const type = el('select', { 'aria-label': 'Custom module type' },
    el('option', { value: 'daily_check', text: 'Daily Check with description' }),
    el('option', { value: 'simple_list', text: 'Daily list' }),
    el('option', { value: 'shopping_list', text: 'Shopping list' }));
  const intro = el('section', { class: 'card' },
    el('h2', { text: 'Custom modules' }),
    el('p', { class: 'muted', text: 'Daily Check with description modules are check-ins with optional notes. Daily lists add items to Day or Plan, with optional points and repetition. Shopping lists are available in Day and keep their checked state until you change it.' }),
    el('form', { class: 'row-form', onsubmit: e => { e.preventDefault(); if (name.value.trim()) act({ action: 'cm_add', name: name.value.trim(), module_type: type.value }); } },
      name, type, el('button', { class: 'primary', text: 'Add module' })));
  if (!s.custom_modules.length) intro.append(el('p', { class: 'muted', text: 'No custom modules yet.' }));
  return el('div', { class: 'settings-display-layout' }, intro, s.custom_modules.map(customModuleCard));
}

function customModuleCard(m) {
  if (m.module_type === 'simple_list') {
    return el('section', { class: 'card custom-module-settings' },
      el('div', { class: 'task-section-heading' },
        el('div', {}, el('h2', { text: m.name }), el('div', { class: 'meta', text: 'Daily list' })),
        el('div', { class: 'cm-actions' },
          el('button', { class: 'link', text: 'Rename', 'aria-label': `Rename ${m.name}`, onclick: () => { const n = prompt('Rename module', m.name); if (n && n.trim()) act({ action: 'cm_rename', id: m.id, name: n.trim() }); } }),
          el('button', { class: 'del', text: '×', 'aria-label': `Remove ${m.name}`, onclick: () => { if (confirm(`Remove "${m.name}"? Past completions and their points stay in your history.`)) act({ action: 'cm_remove', id: m.id }); } }))),
      el('p', { class: 'muted', text: 'Add one-day items in Day, or plan items here with daily, weekly, or no repetition.' }));
  }
  if (m.module_type === 'shopping_list') {
    return el('section', { class: 'card custom-module-settings shopping-list-settings' },
      el('div', { class: 'task-section-heading' },
        el('div', {}, el('h2', { text: m.name }), el('div', { class: 'meta', text: 'Shopping list' })),
        el('div', { class: 'cm-actions' },
          el('button', { class: 'link', text: 'Rename', 'aria-label': `Rename ${m.name}`, onclick: () => { const n = prompt('Rename list', m.name); if (n && n.trim()) act({ action: 'cm_rename', id: m.id, name: n.trim() }); } }),
          el('button', { class: 'del', text: '×', 'aria-label': `Remove ${m.name}`, onclick: () => { if (confirm(`Remove the “${m.name}” list and all its items?`)) act({ action: 'cm_remove', id: m.id }); } }))),
      shoppingListSection(m, false, true));
  }
  const label = el('input', { placeholder: 'New input, e.g. Felt anxious', maxlength: 255, autocomplete: 'off', 'aria-label': `New input for ${m.name}` });
  const pts = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 100, class: 'pts-in', placeholder: 'pts', 'aria-label': 'Points' });
  const ask = el('input', { type: 'checkbox', 'aria-label': 'Ask for more description when checked' });
  return el('section', { class: 'card custom-module-settings' },
    el('div', { class: 'task-section-heading' },
      el('div', {}, el('h2', { text: m.name }), el('div', { class: 'meta', text: 'Daily Check with description' })),
      el('div', { class: 'cm-actions' },
        el('button', { class: 'link', text: 'Rename', 'aria-label': `Rename ${m.name}`, onclick: () => { const n = prompt('Rename module', m.name); if (n && n.trim()) act({ action: 'cm_rename', id: m.id, name: n.trim() }); } }),
        el('button', { class: 'del', text: '×', 'aria-label': `Remove ${m.name}`, onclick: () => { if (confirm(`Remove "${m.name}" from the Day tab? Past check-ins and their points stay in your history.`)) act({ action: 'cm_remove', id: m.id }); } }))),
    m.items.length
      ? el('ul', { class: 'list' }, m.items.map(i => customItemSettingsRow(i)))
      : el('p', { class: 'muted', text: 'No inputs yet. Add the first one below.' }),
    el('form', { class: 'row-form cm-add-item', onsubmit: e => {
      e.preventDefault();
      if (!label.value.trim()) return;
      act({ action: 'cm_item_add', module_id: m.id, label: label.value.trim(), points: pts.value === '' ? null : Number(pts.value), ask_detail: ask.checked });
    } }, label, pts,
      el('label', { class: 'cm-check-label' }, ask, 'Ask for more description'),
      el('button', { class: 'primary', text: 'Add input' })));
}

function moduleLayoutSettingsCard(tab, entries, savedLayouts = {}) {
  const title = tab === 'day' ? 'Day module display' : 'Plan module display';
  return el('section', { class: 'card module-layout-settings' },
    el('h2', { text: title }),
    el('p', { class: 'muted', text: 'Choose a card that opens the full list, or show the list inline. These choices also apply in each module’s settings.' }),
    ...entries.map(entry => {
      const select = el('select', { 'aria-label': `${entry.label} display`, 'data-demo-preference': 'layout' },
        el('option', { value: 'modules', text: 'Card · tap to open' }),
        el('option', { value: 'list', text: 'List · show inline' }));
      const moduleDefault = tab === 'day' ? entry.dayLayout : entry.planLayout;
      select.value = savedLayouts[entry.key] || (moduleDefault === 'list' ? 'list' : 'modules');
      select.addEventListener('change', () => {
        // Read the latest local choices; several selects can change before the next sync.
        const next = { ...(tab === 'day' ? S.dayModuleLayouts : S.planModuleLayouts) };
        next[entry.key] = select.value === 'list' ? 'list' : 'modules';
        saveModuleLayoutsPreference(tab, next);
      });
      return el('label', { class: 'field module-layout-setting-row' }, el('span', { text: entry.label }), select);
    }));
}

function customItemSettingsRow(i) {
  const li = el('li', {},
    el('div', { class: 'body' },
      el('div', { class: 'title', text: i.label }),
      el('div', { class: 'meta', text: `${plural(i.points, 'pt')}${i.ask_detail ? ' · asks for description' : ''}` })),
    el('button', { class: 'link', text: 'Edit', 'aria-label': `Edit ${i.label}`, onclick: () => editCustomItem(li, i) }),
    el('button', { class: 'del', text: '×', 'aria-label': `Remove ${i.label}`, onclick: () => { if (confirm(`Remove "${i.label}"? Past check-ins and their points stay in your history.`)) act({ action: 'cm_item_remove', id: i.id }); } }));
  return li;
}

function editCustomItem(li, i) {
  const label = el('input', { value: i.label, maxlength: 255, 'aria-label': 'Input label' });
  const pts = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 100, class: 'pts-in', value: String(i.points), 'aria-label': 'Points' });
  const ask = el('input', { type: 'checkbox', checked: i.ask_detail, 'aria-label': 'Ask for more description when checked' });
  li.replaceChildren(el('form', {
    class: 'row-form edit',
    onsubmit: e => {
      e.preventDefault();
      if (!label.value.trim()) return;
      act({ action: 'cm_item_update', id: i.id, label: label.value.trim(), points: pts.value === '' ? null : Number(pts.value), ask_detail: ask.checked });
    },
  }, label, pts,
    el('label', { class: 'cm-check-label' }, ask, 'Ask for more description'),
    el('button', { class: 'primary', text: 'Save' }),
    el('button', { type: 'button', class: 'link', text: 'Cancel', onclick: () => render() })));
  label.focus();
}
async function renderSettings(epoch) {
  leaveOverviewMode();
  const s = await get({ view: 'settings' });
  if (!renderIsCurrent(epoch, 'settings')) return;
  S.dayModuleOrder = Array.isArray(s.day_module_order) ? s.day_module_order : [];
  S.planModuleOrder = Array.isArray(s.plan_module_order) ? s.plan_module_order : [];
  S.dayModuleLayouts = s.day_module_layouts && typeof s.day_module_layouts === 'object' ? s.day_module_layouts : {};
  S.planModuleLayouts = s.plan_module_layouts && typeof s.plan_module_layouts === 'object' ? s.plan_module_layouts : {};
  accountSettings = s;
  setGradesNavigation(!!s.grades?.enabled);
  S.rules = s.rules;
  const demoLayout = readDemoLayout();
  S.dayLayout = DEMO_MODE && demoLayout.day ? demoLayout.day : (s.day_layout === 'list' ? 'list' : 'modules');
  S.planLayout = DEMO_MODE && demoLayout.plan ? demoLayout.plan : (s.plan_layout === 'list' ? 'list' : 'modules');
  if (DEMO_MODE) {
    S.dayModuleLayouts = demoLayout.dayModuleLayouts || S.dayModuleLayouts;
    S.planModuleLayouts = demoLayout.planModuleLayouts || S.planModuleLayouts;
  }
  // The Settings landing page needs only its previews. Build forms when a card opens.
  if (!S.settingsModule) {
    const palette = document.documentElement.dataset.palette || 'blue';
    const light = document.documentElement.dataset.theme === 'light';
    const previews = [
      ['display', 'Display/Layout', `Day and Plan layouts · ${light ? 'Light' : 'Dark'} · ${palette}`],
      ['tasks', 'Task Modules', 'Task lists and check-ins'],
      ['budgets', 'Budgets', 'Weekly and monthly budgets'],
      ['goals', 'Goals', 'Goal modules and categories'],
      ['lms', 'LMS Assignments', s.lms?.enabled ? `${plural(s.lms.sources.length, 'class feed')} · enabled` : 'Optional BYU Canvas / Learning Suite feeds'],
      ...(!DEMO_MODE ? [['grades', 'Grades', s.grades?.enabled ? 'Canvas grades and GPA · enabled' : 'Optional Canvas grades and GPA']] : []),
      ['account', 'Account & Security', `Passkeys · Spending export ${s.external_api_enabled ? 'on' : 'off'}`],
    ];
    replaceContent(viewHeading('Settings', 'Personalize your Strive workspace'),
      el('div', { class: 'module-grid settings-modules' }, previews.map(([key, title, summary]) =>
        moduleCard('settings', key, title, summary, 'Open settings'))));
    return;
  }

  const dayView = el('section', { class: 'card' },
    el('h2', { text: 'Day view layout' }),
    el('p', { class: 'muted', text: 'Choose how the Day tab displays your information.' }),
    el('div', { class: 'seg' }, ['modules', 'list'].map(layout => el('button', {
      type: 'button', class: S.dayLayout === layout ? 'on' : '',
      text: layout === 'modules' ? 'Modules' : 'List',
      'aria-pressed': S.dayLayout === layout ? 'true' : 'false',
      'data-demo-preference': 'layout',
      onclick: () => saveLayoutPreference('day', layout),
    }))));

  const planView = el('section', { class: 'card' },
    el('h2', { text: 'Plan view layout' }),
    el('p', { class: 'muted', text: 'Choose whether the Plan tab shows each planning section as a list or as module cards.' }),
    el('div', { class: 'seg' }, ['modules', 'list'].map(layout => el('button', {
      type: 'button', class: S.planLayout === layout ? 'on' : '',
      text: layout === 'modules' ? 'Modules' : 'List',
      'aria-pressed': S.planLayout === layout ? 'true' : 'false',
      'data-demo-preference': 'layout',
      onclick: () => saveLayoutPreference('plan', layout),
    }))));

  const pat = el('input', { placeholder: 'Text in task, e.g. laundry', maxlength: 100, autocomplete: 'off', 'aria-label': 'Text' });
  const pts = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 100, class: 'pts-in', placeholder: 'pts', 'aria-label': 'Points' });
  const rules = el('section', { class: 'card' },
    el('h2', { text: 'Point rules' }),
    el('p', { class: 'muted', text: 'If a task contains the text, it earns the points. The longest match wins. A number typed on the task always overrides.' }),
    el('form', {
      class: 'row-form',
      onsubmit: e => { e.preventDefault(); act({ action: 'rule_add', pattern: pat.value, points: pts.value === '' ? null : Number(pts.value) }); },
    }, pat, pts, el('button', { class: 'primary', text: 'Add' })),
    s.rules.length
      ? el('ul', { class: 'list' }, s.rules.map(r => el('li', {},
          el('div', { class: 'body', text: `“${r.pattern}” → ${plural(r.points, 'pt')}` }),
          el('button', { class: 'del', 'aria-label': 'Delete', text: '×',
            onclick: () => act({ action: 'rule_delete', id: r.id }) }))))
      : el('p', { class: 'muted', text: 'No rules yet.' }),
    el('button', { class: 'plus', text: 'Re-score existing tasks with these rules',
      onclick: () => act({ action: 'rules_apply' }, { then: r => toast(`Re-scored ${plural(r.updated, 'task')}`) }) }));

  const catName = el('input', { placeholder: 'New category', maxlength: 50, autocomplete: 'off', 'aria-label': 'Category' });
  const cats = el('section', { class: 'card' },
    el('h2', { text: 'Spending categories' }),
    el('form', {
      class: 'row-form',
      onsubmit: e => { e.preventDefault(); if (catName.value.trim()) act({ action: 'category_add', name: catName.value }); },
    }, catName, el('button', { class: 'primary', text: 'Add' })),
    el('ul', { class: 'list' }, s.categories.map(c => el('li', {},
      el('div', { class: 'body', text: c.name }),
      el('button', { class: 'del', 'aria-label': 'Delete', text: '×',
        onclick: () => { if (confirm(`Delete "${c.name}"? Past expenses stay, uncategorized.`)) act({ action: 'category_delete', id: c.id }); } })))));

  const goalName = el('input', { placeholder: 'Goal section name', maxlength: 80, autocomplete: 'off', 'aria-label': 'Goal section name' });
  const goalTypes = el('section', { class: 'card' },
    el('h2', { text: 'Goal categories' }),
    el('p', { class: 'muted', text: 'Create categories such as Spiritual, Health, or Learning. Add specific goals to a category from Plan.' }),
    el('form', { class: 'row-form', onsubmit: e => { e.preventDefault(); if (goalName.value.trim()) act({ action: 'goal_type_add', label: goalName.value.trim() }); } },
      goalName, el('button', { class: 'primary', text: 'Add category' })),
    s.goal_types.length
      ? el('ul', { class: 'list' }, s.goal_types.map(g => el('li', {},
          el('div', { class: 'body' }, el('div', { class: 'title', text: g.label })),
          el('button', { class: 'link', text: 'Edit', 'aria-label': 'Edit ' + g.label, onclick: () => { const n = prompt('Rename goal category', g.label); if (n && n.trim()) act({ action: 'goal_type_rename', goal_type: g.goal_key, label: n.trim() }); } }),
          el('button', { class: 'del', 'aria-label': 'Remove ' + g.label, text: '×', onclick: () => { if (confirm('Remove this goal category from future use? Existing history remains.')) act({ action: 'goal_type_remove', goal_type: g.goal_key }); } }))))
      : el('p', { class: 'muted', text: 'No additional goal sections yet.' }));

  const customModulesPanel = customModulesSettings(s);
  const lmsPanel = lmsSettingsPanel(s);

  const pkName = el('input', { value: 'New device', maxlength: 100, autocomplete: 'off', 'aria-label': 'Passkey name' });
  const passkeys = el('section', { class: 'card' },
    el('h2', { text: 'Passkeys' }),
    el('p', { class: 'muted', text: 'Add a passkey on the device you are using right now (for example, your computer) so you can sign in with it too.' }),
    el('div', { class: 'row-form' }, pkName,
      el('button', {
        class: 'primary', text: 'Add passkey',
        onclick: async () => {
          try {
            await confirmEncryptionStepUp();
            await registerPasskey(pkName.value.trim() || 'Passkey');
            toast('Passkey added');
          } catch (e) {
            toast(e.name === 'NotAllowedError' ? 'Cancelled'
              : e.name === 'InvalidStateError' ? 'This device already has a passkey for this site'
              : e.message);
          }
        },
      })));
      const cur = getThemePreference ? getThemePreference() : getTheme();
  const themeDescription = cur === 'system' ? `Follow system (${getTheme()})` : cur === 'dark' ? 'Dark' : 'Light';
  const palette = getPalette();
  const appearance = el('section', { class: 'card' },
    el('h2', { text: 'Appearance' }),
    el('div', { class: 'seg' }, ['dark', 'light', 'system'].map(t =>
      el('button', {
        type: 'button', class: cur === t ? 'on' : '', text: t === 'dark' ? 'Dark' : t === 'light' ? 'Light' : 'Follow system',
        'aria-pressed': String(cur === t),
        'data-demo-preference': 'theme',
        onclick: () => { setTheme(t); render(); },
      }))));
  const themeColors = el('section', { class: 'card' },
    el('h2', { text: 'Theme color' }),
    el('p', { class: 'muted', text: 'Choose the app’s accent colors. This works with either light or dark mode.' }),
    el('div', { class: 'seg' }, ['blue', 'fall', 'minimal'].map(p => el('button', {
      type: 'button', class: palette === p ? 'on' : '',
      text: p === 'blue' ? 'Blue' : p === 'fall' ? 'Fall' : 'Minimal',
      'aria-pressed': palette === p ? 'true' : 'false',
      'data-demo-preference': 'theme',
      onclick: () => { setPalette(p); render(); },
    }))));
  const einkEnabled = getEinkDisplay();
  const einkSwitch = el('button', {
    type: 'button', class: 'ios-switch', role: 'switch', 'aria-checked': einkEnabled ? 'true' : 'false',
    'aria-label': 'E-ink display', 'data-demo-preference': 'theme',
    onclick: () => { setEinkDisplay(!getEinkDisplay()); render(); },
  }, el('span', { class: 'ios-switch-knob', 'aria-hidden': 'true' }));
  const einkCard = el('section', { class: 'card' },
    el('h2', { text: 'E-ink display' }),
    el('p', { class: 'muted', text: 'Use a high-contrast, grayscale-friendly layout with flat backgrounds, no glass blur, and fewer visual effects.' }),
    el('div', { class: 'api-enable-row' }, el('span', { text: einkEnabled ? 'E-ink display on' : 'E-ink display off' }), einkSwitch));
  const weekStartOptions = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  const weekStartDay = el('select', {
    'aria-label': 'First day of the week',
    onchange: () => act({ action: 'week_starts_on_save', day: Number(weekStartDay.value) }, { then: () => toast('Week start day saved') }),
  }, weekStartOptions.map((label, day) => el('option', { value: String(day), text: label })));
  weekStartDay.value = String(Number(s.week_starts_on) || 0);
  const weekStartCard = el('section', { class: 'card' },
    el('h2', { text: 'Week starts on' }),
    el('p', { class: 'muted', text: 'This sets the week boundaries used for Day pacing, Plan, and Data.' }),
    el('label', { class: 'field' }, 'First day of the week', weekStartDay));
  const externalApiEnabled = Boolean(s.external_api_enabled);
  const externalApiConfigured = Boolean(s.external_api_configured);
  const externalApiSwitch = el('button', {
    type: 'button', class: 'ios-switch', role: 'switch',
    'aria-checked': externalApiEnabled ? 'true' : 'false',
    'aria-label': 'Enable spending export API',
    disabled: !externalApiConfigured,
    onclick: () => act({ action: 'external_api_set_enabled', enabled: !externalApiEnabled }, { then: () => toast(externalApiEnabled ? 'API disabled' : 'API enabled') }),
  }, el('span', { class: 'ios-switch-knob', 'aria-hidden': 'true' }));
  const apiEndpoint = `${location.origin}/external-api.php`;
  const apiKeyPanel = S.generatedApiKey
    ? el('div', { class: 'api-key-panel' },
        el('p', { class: 'muted', text: 'Copy this key now. It is shown only once; generate a new key if you lose it.' }),
        el('code', { class: 'api-key-value', text: S.generatedApiKey }),
        el('button', { type: 'button', class: 'plus', text: 'Copy API key', onclick: async () => {
          try { await navigator.clipboard.writeText(S.generatedApiKey); toast('API key copied'); }
          catch { toast('Clipboard access failed; select and copy the key above'); }
        } }))
    : null;
  const externalApi = el('section', { class: 'card external-api-settings' },
    el('h2', { text: 'Spending export API' }),
    el('p', { class: 'muted', text: 'Allow Google Apps Script or another server-side client to read your Strive spending records and write them to a spreadsheet. The API key is stored as a hash and can only be viewed when first generated.' }),
    el('div', { class: 'api-enable-row' }, el('span', { text: externalApiEnabled ? 'Export API enabled' : externalApiConfigured ? 'Export API disabled' : 'Generate a key to enable exports' }), externalApiSwitch),
    el('div', { class: 'row-form api-key-actions' },
      el('button', { type: 'button', class: 'primary', text: externalApiConfigured ? 'Generate / rotate key' : 'Generate API key', onclick: () => {
        if (externalApiConfigured && !confirm('Rotate the API key? Any scripts using the old key will stop working.')) return;
        confirmEncryptionStepUp().then(() => act({ action: 'external_api_generate' }, { then: result => { S.generatedApiKey = result.api_key; toast('New API key generated'); } })).catch(e => toast(e.message));
      } }),
      externalApiConfigured ? el('button', { type: 'button', class: 'del', text: 'Revoke key', onclick: () => {
        if (!confirm('Revoke this API key? Connected export scripts will stop working.')) return;
        act({ action: 'external_api_revoke' }, { then: () => { S.generatedApiKey = null; toast('API key revoked'); } });
      } }) : null),
    apiKeyPanel,
    el('p', { class: 'api-endpoint' }, el('strong', { text: 'Endpoint: ' }), el('code', { text: apiEndpoint })),
    el('p', { class: 'muted', text: 'Send an HTTPS POST with Content-Type: application/json and Authorization: Bearer YOUR_API_KEY. The JSON response contains expense_id, date, amount, description, and category. When description encryption is on, descriptions are ciphertext and the response includes the encryption format and salt; an export script must decrypt them before writing readable text. Use expense_id to update matching spreadsheet rows. Requests return up to 500 records by default; follow next_after_id while has_more is true.' }),
    el('pre', { class: 'api-example', text: JSON.stringify({ version: 1, type: 'spending_export', date_from: '2026-01-01', date_to: '2026-12-31', limit: 500, after_id: 0 }, null, 2) }));
  const encryptionEnabled = Number(s.text_encryption_state) === 1;
  const encryptionPending = [2, 3].includes(Number(s.text_encryption_state));
  const encryptionSwitch = el('button', {
    type: 'button', class: 'ios-switch', role: 'switch', 'aria-checked': encryptionEnabled || encryptionPending ? 'true' : 'false',
    'aria-label': 'Encrypt free-text database fields',
    onclick: async () => {
      try {
        if (encryptionPending) {
          if (!textCryptoKey) await unlockTextEncryption(s);
          await confirmEncryptionStepUp();
          await runEncryptionMigration(Number(s.text_encryption_state));
        } else if (encryptionEnabled) await disableDatabaseEncryption(s);
        else await enableDatabaseEncryption(s);
        await render();
      } catch (e) { toast(e.message); }
    },
  }, el('span', { class: 'ios-switch-knob', 'aria-hidden': 'true' }));
  const encryptionCard = el('section', { class: 'card security-option' },
    el('h2', { text: 'Encrypt text in the database' }),
    el('p', { class: 'muted', text: 'Encrypt task notes, expense descriptions, custom-module details, and imported assignment titles in your database. Dates, amounts, categories, and task/item titles stay readable for planning, rules, and reports. Your passphrase is never sent to the server; losing it means encrypted descriptions cannot be recovered.' }),
    el('div', { class: 'api-enable-row' }, el('span', { text: encryptionPending ? 'Encryption migration needs to resume' : encryptionEnabled ? 'Description encryption is on' : 'Description encryption is off' }), encryptionSwitch),
    el('p', { class: 'muted', text: 'Existing descriptions are converted only after you turn this on. Keep this browser open until conversion finishes.' }));
  let localOfflineConfig = null;
  try { localOfflineConfig = JSON.parse(localStorage.getItem(offlineConfigKey(String(s.username))) || 'null'); } catch {}
  const localOfflineEnabled = Boolean(localOfflineConfig?.enabled);
  let rejectedOfflineWrites = [];
  if (localOfflineEnabled) {
    try { rejectedOfflineWrites = (await idbRequest('outbox', 'readonly', store => store.getAll())).filter(row => row.user === String(s.username) && row.failed); }
    catch { rejectedOfflineWrites = []; }
  }
  const rejectedNotice = rejectedOfflineWrites.length ? el('div', { class: 'offline-rejected-notice', role: 'status' },
    el('p', { text: `${rejectedOfflineWrites.length} offline change${rejectedOfflineWrites.length === 1 ? ' was' : 's were'} rejected and will not be retried automatically.` }),
    el('ul', { class: 'list' }, rejectedOfflineWrites.slice(0, 5).map(row => el('li', { text: row.failure || 'Server rejected this change.' }))),
    el('button', { type: 'button', class: 'link', text: 'Remove rejected changes', onclick: async () => {
      if (!confirm('Remove the rejected offline changes from this browser?')) return;
      for (const row of rejectedOfflineWrites) await idbRequest('outbox', 'readwrite', store => store.delete(row.id));
      await render();
    } })) : null;
  const offlineSwitch = el('button', {
    type: 'button', class: 'ios-switch', role: 'switch', 'aria-checked': localOfflineEnabled ? 'true' : 'false',
    'aria-label': 'Enable encrypted offline access',
    onclick: async () => {
      try {
        if (localOfflineEnabled) {
          const queue = await idbRequest('outbox', 'readonly', store => store.getAll());
          const pending = queue.filter(row => row.user === String(s.username) && !row.failed).length;
          if (!confirm(pending ? `Turn off offline access and discard ${pending} unsynced change${pending === 1 ? '' : 's'}?` : 'Turn off offline access and remove this device’s encrypted offline cache?')) return;
          await saveOfflineSettings(false, String(s.username));
          toast('Offline access turned off for this device.');
        } else {
          const first = await askSecretPair('Set offline passphrase', 'This protects the offline data stored in this browser. You may use the same phrase as database encryption.', 'Offline passphrase');
          if (first === null) return;
          await saveOfflineSettings(true, String(s.username), first);
          await storeOfflineView(JSON.stringify({ view: 'settings' }), s);
          toast('Encrypted offline access is enabled on this device.');
        }
        await render();
      } catch (e) { toast(e.message); }
    },
  }, el('span', { class: 'ios-switch-knob', 'aria-hidden': 'true' }));
  const offlineCard = el('section', { class: 'card security-option' },
    el('h2', { text: 'Offline access' }),
    el('p', { class: 'muted', text: 'Keep recently opened Day, Plan, Data, and Settings screens in an encrypted cache on this browser. Changes made while offline are encrypted locally and sent when the connection returns. After your first unlock, this browser can remember the derived key to avoid repeated prompts.' }),
    rejectedNotice,
    el('div', { class: 'api-enable-row' }, el('span', { text: localOfflineEnabled ? 'Encrypted offline access is on' : 'Offline access is off' }), offlineSwitch),
    el('p', { class: 'muted', text: 'Offline access is per browser/device. Open the screens you need while online so they are available later.' }));
  const deviceUnlockCard = el('section', { class: 'card security-option' },
    el('h2', { text: 'Remember encryption unlock on this device' }),
    el('p', { class: 'muted', text: 'After you unlock encrypted data once, this browser remembers a non-exportable derived key in its local profile. This avoids repeated passphrase prompts. Anyone who can use this browser profile may be able to unlock your data.' }),
    el('button', { type: 'button', class: 'link', text: 'Forget saved unlocks on this device', onclick: async () => {
      if (!confirm('Forget the saved database and offline unlock keys on this browser? You will need your passphrase again to unlock encrypted data.')) return;
      try {
        await forgetRememberedKey(String(s.username), 'database');
        await forgetRememberedKey(String(s.username), 'offline');
        textCryptoKey = null; offlineCryptoKey = null; offlineKeyUser = null; offlineEnabled = false;
        decryptedTextCache.clear();
        invalidateViews();
        toast('Saved unlocks forgotten on this device.');
        await render();
      } catch (e) { toast(e.message); }
    } }));
  const currentPassword = el('input', { type: 'password', autocomplete: 'current-password', placeholder: 'Current password (if set)' });
  const newPassword = el('input', { type: 'password', autocomplete: 'new-password', minlength: 12, placeholder: 'New password (12+ characters)' });
  const deleteUsername = el('input', { autocomplete: 'off', required: true, placeholder: 'Your username', 'aria-label': 'Type your username to confirm account deletion' });
  const deletePassword = el('input', { type: 'password', autocomplete: 'current-password', required: true, placeholder: 'Current password' });
  const deletion = inlinePanel('Delete account', [
    el('p', { text: 'Permanently delete your account, goals, tasks, spending history, settings, and passkeys. This cannot be undone.' }),
    el('label', { class: 'field' }, 'Type your username to confirm', deleteUsername),
    el('form', { class: 'delete-form', onsubmit: async e => {
      e.preventDefault();
      if (!confirm('Permanently delete your Strive account and all its data?')) return;
      try { await deleteAccountWithPassword(deleteUsername.value, deletePassword.value); await saveOfflineSettings(false, String(s.username)); await forgetRememberedKey(String(s.username), 'database').catch(() => {}); localStorage.removeItem('sts-offline-user'); textCryptoKey = null; decryptedTextCache.clear(); showLogin(); $('login-msg').textContent = 'Your account and data have been deleted.'; }
      catch (err) { toast(err.message); }
    } },
      el('label', { class: 'field' }, 'Confirm with your password', deletePassword),
      el('button', { class: 'danger-button', text: 'Delete account with password' })),
    el('p', { class: 'muted', text: 'Or confirm with a passkey:' }),
    el('button', { class: 'danger-button', type: 'button', text: 'Delete account with passkey', onclick: async () => {
      if (!deleteUsername.value.trim()) { toast('Enter your username first'); deleteUsername.focus(); return; }
      if (!confirm('Permanently delete your Strive account and all its data?')) return;
      try { await deleteAccountWithPasskey(deleteUsername.value); await saveOfflineSettings(false, String(s.username)); await forgetRememberedKey(String(s.username), 'database').catch(() => {}); localStorage.removeItem('sts-offline-user'); textCryptoKey = null; decryptedTextCache.clear(); showLogin(); $('login-msg').textContent = 'Your account and data have been deleted.'; }
      catch (err) { toast(err.name === 'NotAllowedError' ? 'Passkey confirmation cancelled' : err.message); }
    } })], { className: 'danger-zone', buttonClass: 'danger-zone-toggle', closeLabel: 'Hide account deletion' });
  const account = el('section', { class: 'card' },
    el('h2', { text: 'Account' }),
    el('form', { class: 'row-form', onsubmit: async e => {
      e.preventDefault();
      try {
        if (!s.has_password) await confirmEncryptionStepUp();
        await changePassword(currentPassword.value, newPassword.value);
        currentPassword.value = ''; newPassword.value = ''; toast('Password updated');
      }
      catch (err) { toast(err.message); }
      } }, currentPassword, newPassword, el('button', { class: 'primary', text: 'Change password' })),
    el('button', { text: 'Sign out', onclick: signOut }), deletion);

  const accountSecurity = el('div', { class: 'settings-display-layout' }, passkeys, account, weekStartCard, externalApi, encryptionCard, offlineCard, deviceUnlockCard);

  // Day and Plan entries are the active modules (by module id), plus LMS on Day when it's enabled.
  const moduleLayoutEntries = !DEMO_MODE && S.settingsModule === 'display' && typeof buildModuleLayoutEntries === 'function' ? await buildModuleLayoutEntries() : [];
  if (!renderIsCurrent(epoch, 'settings')) return;
  const customDayEntries = (s.custom_modules || []).map(m => ({ key: `cm-${m.id}`, label: m.name, module_type: m.module_type }));
  const customPlanEntries = customDayEntries.filter(m => m.module_type === 'simple_list');
  const dayOrderEntries = [...moduleLayoutEntries, ...customDayEntries, ...(s.lms?.enabled ? [{ key: 'assignments', label: 'LMS assignments' }] : [])];
  const planOrderEntries = [...moduleLayoutEntries, ...customPlanEntries, ...(s.lms?.enabled ? [{ key: 'assignments', label: 'LMS assignments' }] : [])];
  const dayOrderCard = moduleOrderSettingsCard('day', 'Day module order', dayOrderEntries, s.day_module_order);
  const planOrderCard = moduleOrderSettingsCard('plan', 'Plan module order', planOrderEntries, s.plan_module_order);
  const dayDisplayCard = moduleLayoutSettingsCard('day', dayOrderEntries, S.dayModuleLayouts);
  const planDisplayCard = moduleLayoutSettingsCard('plan', planOrderEntries, S.planModuleLayouts);
  const displayLayout = DEMO_MODE
    ? el('div', { class: 'settings-display-layout' }, dayView, planView, appearance, themeColors, einkCard)
    : el('div', { class: 'settings-display-layout' }, appearance, themeColors, einkCard,
      dayDisplayCard, planDisplayCard, dayOrderCard, planOrderCard);

    const moduleSettings = !DEMO_MODE && ['tasks', 'budgets', 'goals'].includes(S.settingsModule) && typeof buildModuleSettingsPanels === 'function'
      ? await buildModuleSettingsPanels(S.settingsModule) : {};
    let gradesSettingsContent = null;
    if (!DEMO_MODE && S.settingsModule === 'grades') {
      await ensureGradesModule();
      if (!renderIsCurrent(epoch, 'settings')) return;
      gradesSettingsContent = window.buildGradesSettingsPanel ? window.buildGradesSettingsPanel(s.grades || {}) : null;
    }
    if (!renderIsCurrent(epoch, 'settings')) return;
    const moduleNote = el('p', { class: 'muted', text: DEMO_MODE ? 'Sign in to create and manage your own modules.' : 'Modules are loading.' });
    const panels = {
      display: ['Display/Layout', displayLayout, `Day and Plan layouts · ${themeDescription} · ${palette === 'fall' ? 'Fall' : palette === 'minimal' ? 'Minimal' : 'Blue'} · E-ink ${einkEnabled ? 'on' : 'off'}`],
      tasks: ['Task Modules', moduleSettings.tasks || moduleNote, moduleSettings.taskSummary || 'Task lists and check-ins'],
      budgets: ['Budgets', moduleSettings.budgets || moduleNote, moduleSettings.budgetSummary || 'Weekly and monthly budgets'],
      goals: ['Goals', moduleSettings.goals || moduleNote, moduleSettings.goalSummary || 'Goal modules and categories'],
      lms: ['LMS Assignments', lmsPanel, s.lms?.enabled ? `${plural(s.lms.sources.length, 'class feed')} · enabled` : 'Optional BYU Canvas / Learning Suite feeds'],
      grades: ['Grades', gradesSettingsContent || moduleNote, s.grades?.enabled ? 'Canvas connection and GPA scale' : 'Optional Canvas grades and GPA'],
      account: ['Account & Security', accountSecurity, `Passkeys · Week starts ${weekStartOptions[Number(s.week_starts_on) || 0]} · Spending export ${externalApiEnabled ? 'on' : 'off'}`],
    };
    if (S.settingsModule && panels[S.settingsModule]) {
      const [title, content] = panels[S.settingsModule];
      showModuleScreen('settings', S.settingsModule, title, 'Your preferences', content);
    } else {
      document.body.classList.remove('module-open');
      $('nav').hidden = false;
      replaceContent(
        viewHeading('Settings', 'Personalize your Strive workspace'),
        el('div', { class: 'module-grid settings-modules' },
          Object.entries(panels).map(([key, [title, , summary]]) => moduleCard('settings', key, title, summary, 'Open settings'))));
    }
}

// ---------- app shell ----------
// Quick slide when switching tabs: new screen enters from the right when moving forward, left when going back.
function playSlide(dir) {
  if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  const c = $('content');
  c.classList.remove('slide-left', 'slide-right');
  void c.offsetWidth;   // restart the animation if it was mid-play
  c.classList.add('slide-' + dir);
  c.addEventListener('animationend', () => c.classList.remove('slide-left', 'slide-right'), { once: true });
}

// After the first screen is up, quietly load the other tabs so the first switch is instant too.
function prefetchViews() {
  const t = today();
  const warm = () => {
    const modernPlan = typeof renderModulePlanScreen === 'function';
    const modernData = typeof renderModuleDataScreen === 'function';
    const dataMode = S.dataMode || 'week';
    const dataParams = dataMode === 'custom'
      ? { mode: dataMode, date: S.date, from: S.dataFrom || S.date, to: S.dataTo || S.date }
      : { mode: dataMode, date: S.date };
    Promise.all([
      modernPlan ? moduleFetch('plan', { date: S.date }) : get({ view: 'week', date: S.date, today: t }, { prefetch: true }),
      modernData ? moduleFetch('data', dataParams)
        : get({ view: 'data', date: S.date, today: t, group: S.dataGroup }, { prefetch: true }),
    ]).catch(() => {});
  };
  if ('requestIdleCallback' in window) requestIdleCallback(warm, { timeout: 700 });
  else setTimeout(warm, 180);
}
let appReady = false;
// Keep local task, goal, and spending changes queued until the normal sync poll confirms receipt.
function taskQueueKey() {
  const user = accountSettings?.username || offlineUser;
  if (!user) throw new Error('Sign in before changing tasks.');
  return `sts-pending-completions:${user}`;
}
function taskIdMapKey() { return `${taskQueueKey()}:id-map`; }
function readTaskIdMap() {
  try { return JSON.parse(localStorage.getItem(taskIdMapKey()) || '{}'); } catch { return {}; }
}
function resolveTaskId(id) {
  const value = Number(id);
  if (value >= 0) return value;
  return Number(readTaskIdMap()[String(value)] ?? value);
}
function readTaskQueue() {
  return JSON.parse(localStorage.getItem(taskQueueKey()) || '{}');
}
function completionKey(endpoint, body) {
  return `${endpoint}|${body.action}|${body.task_id ?? body.id}|${body.occurrence_date || ''}`;
}
function pendingTaskDone(endpoint, body, fallback) {
  try { return readTaskQueue()[completionKey(endpoint, body)]?.body.done ?? fallback; }
  catch { return fallback; }
}
const activeTaskMutationIds = new Set();
const expenseCreateWaiters = new Map();
function waitForExpenseCreate(mutationId) {
  return expenseCreateWaiters.get(mutationId)?.promise || Promise.resolve(null);
}
function queueTaskCompletion(endpoint, body) {
  return queueTaskMutation(endpoint, body, completionKey(endpoint, body));
}
function queueTaskMutation(endpoint, body, key = null) {
  if (DEMO_MODE) throw new Error('This demo is read only.');
  const queue = readTaskQueue();
  const mutationId = crypto.randomUUID();
  if (body.action === 'expense_create') {
    let resolve, reject;
    const promise = new Promise((res, rej) => { resolve = res; reject = rej; });
    promise.catch(() => {});
    expenseCreateWaiters.set(mutationId, { promise, resolve, reject });
  }
  const queueKey = key || `${endpoint}|${body.action}|${mutationId}`;
  queue[queueKey] = { endpoint, body: { ...body, _mutation_id: mutationId } };
  localStorage.setItem(taskQueueKey(), JSON.stringify(queue));
  // Keep the optimistic UI, but send the mutation immediately when possible.
  // The durable local queue remains until the server acknowledges it.
  if (navigator.onLine && appReady) {
    setTimeout(() => flushTaskCompletions().catch(() => {}), 0);
  }
  return mutationId;
}
function cancelQueuedTaskMutation(mutationId, localTaskId = null) {
  let cancelled = false;
  let inFlight = false;
  try {
    const key = taskQueueKey(), queue = JSON.parse(localStorage.getItem(key) || '{}');
    for (const [queueKey, entry] of Object.entries(queue)) {
      const body = entry.body || {};
      const localIds = [body.id, body.local_task_id, body.local_expense_id].map(Number);
      if (body._mutation_id === mutationId || (localTaskId !== null && localIds.includes(Number(localTaskId)))) {
        if (activeTaskMutationIds.has(body._mutation_id)) { inFlight = true; continue; }
        delete queue[queueKey];
        cancelled = true;
        const waiter = expenseCreateWaiters.get(body._mutation_id);
        if (waiter) { waiter.resolve({ cancelled: true }); expenseCreateWaiters.delete(body._mutation_id); }
      }
    }
    localStorage.setItem(key, JSON.stringify(queue));
  } catch {}
  return cancelled && !inFlight;
}
function updateModuleDayCache(date, update) {
  for (const [key, text] of moduleViewCache) {
    const query = new URLSearchParams(key);
    if (query.get('view') !== 'day' || (date && query.get('date') !== date)) continue;
    const data = JSON.parse(text);
    update(data);
    moduleViewCache.set(key, JSON.stringify(data));
    storeOfflineView(`modules:${key}`, data).catch(() => {});
  }
}
function resolvePendingExpense(localId, serverId, mutationId) {
  updateModuleDayCache(null, cached => {
    for (const budget of cached.budgets || []) {
      budget.expenses_today = (budget.expenses_today || []).map(expense => {
        if (Number(expense.id) !== Number(localId)) return expense;
        const resolved = { ...expense, id: Number(serverId) };
        if (resolved._pendingMutationId === mutationId) delete resolved._pendingMutationId;
        return resolved;
      });
    }
  });
}
function moveCompletedToBottom(list) {
  if (!list) return;
  const rows = [...list.children].filter(row => !row.classList.contains('muted'));
  for (const row of rows.filter(row => !row.classList.contains('done'))) list.append(row);
  for (const row of rows.filter(row => row.classList.contains('done'))) list.append(row);
}
function updateLegacyDayCache(date, update) {
  for (const [key, text] of viewCache) {
    let params;
    try { params = JSON.parse(key); } catch { continue; }
    if (params.view !== 'day' || params.date !== date) continue;
    const data = JSON.parse(text);
    update(data);
    viewCache.set(key, JSON.stringify(data));
    storeOfflineView(key, data).catch(() => {});
  }
}
function updateLegacyExpenseCaches(expense, direction) {
  for (const [key, text] of viewCache) {
    let params, data;
    try { params = JSON.parse(key); data = JSON.parse(text); } catch { continue; }
    if (params.view !== 'day' || !data.week || expense.expense_date < data.week.week_start || expense.expense_date > data.week.week_end) continue;
    if (params.date === expense.expense_date) {
      const rows = data.expenses || [];
      data.expenses = direction > 0
        ? (rows.some(item => Number(item.id) === Number(expense.id)) ? rows : [...rows, expense])
        : rows.filter(item => Number(item.id) !== Number(expense.id));
    }
    data.week.spent_cents = Number(data.week.spent_cents || 0) + direction * Number(expense.amount_cents || 0);
    if (params.date > expense.expense_date && data.day_progress) {
      data.day_progress.spent_before_today_cents = Number(data.day_progress.spent_before_today_cents || 0)
        + direction * Number(expense.amount_cents || 0);
    }
    viewCache.set(key, JSON.stringify(data));
    storeOfflineView(key, data).catch(() => {});
  }
}
let flushingTaskQueue = false;
async function flushTaskCompletions({ keepalive = false } = {}) {
  if (flushingTaskQueue) return;
  const ownerKey = taskQueueKey();
  let flushFailed = false;
  flushingTaskQueue = true;
  try {
    const snapshot = readTaskQueue();
    const persistedIds = readTaskIdMap();
    const resolvedTaskIds = new Map(Object.entries(persistedIds).map(([local, remote]) => [Number(local), Number(remote)]));
    for (const [key, entry] of Object.entries(snapshot)) {
      if (taskQueueKey() !== ownerKey) return;
      const body = { ...entry.body };
      if (Number(body.id) < 0 && resolvedTaskIds.has(Number(body.id))) body.id = resolvedTaskIds.get(Number(body.id));
      if (Number(body.task_id) < 0 && resolvedTaskIds.has(Number(body.task_id))) body.task_id = resolvedTaskIds.get(Number(body.task_id));
      if (Array.isArray(body.ids)) {
        body.ids = body.ids.map(id => resolvedTaskIds.get(Number(id)) ?? Number(id));
      }
      const mutationId = String(body._mutation_id || '');
      activeTaskMutationIds.add(mutationId);
      let result;
      try {
        result = await fetch(entry.endpoint, { method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body), keepalive }).then(handle);
      } catch (error) {
        flushFailed = true;
        const waiter = expenseCreateWaiters.get(mutationId);
        if (waiter) { waiter.reject(error); expenseCreateWaiters.delete(mutationId); }
        throw error;
      } finally {
        activeTaskMutationIds.delete(mutationId);
      }
      const localRecordId = body.local_task_id ?? body.local_expense_id;
      if (localRecordId && result?.id) {
        resolvedTaskIds.set(Number(localRecordId), Number(result.id));
      }
      if (body.action === 'expense_create' && Number(body.local_expense_id) < 0 && result?.id) {
        resolvePendingExpense(body.local_expense_id, result.id, body._mutation_id);
      }
      if (body.action === 'cm_shopping_item_add' && Number(body.local_custom_item_id) < 0 && result?.id) {
        resolvedTaskIds.set(Number(body.local_custom_item_id), Number(result.id));
      }
      if ((localRecordId || body.action === 'cm_shopping_item_add') && result?.id) {
        const localId = Number(localRecordId ?? body.local_custom_item_id);
        if (localId < 0) {
          persistedIds[String(localId)] = Number(result.id);
          try { localStorage.setItem(taskIdMapKey(), JSON.stringify(persistedIds)); } catch {}
        }
      }
      const latest = JSON.parse(localStorage.getItem(ownerKey) || '{}');
      if (latest[key]?.body._mutation_id === entry.body._mutation_id) delete latest[key];
      localStorage.setItem(ownerKey, JSON.stringify(latest));
      markSaved();
      const expenseWaiter = expenseCreateWaiters.get(mutationId);
      if (expenseWaiter) { expenseWaiter.resolve(result); expenseCreateWaiters.delete(mutationId); }
    }
  } finally {
    flushingTaskQueue = false;
    // A change can be added while a previous snapshot is being flushed.
    // Drain that newer entry promptly instead of waiting for the next poll.
    let hasPending = false;
    try { hasPending = Object.keys(readTaskQueue()).length > 0; } catch {}
    if (!flushFailed && hasPending && navigator.onLine && appReady && !document.hidden) {
      setTimeout(() => flushTaskCompletions().catch(() => {}), 50);
    }
  }
}
let savedChangesPending = false;
function markSaved() { savedChangesPending = true; }
const screenScrollPositions = new Map();
let renderedScreenKey = null;
let renderEpoch = 0;
function renderIsCurrent(epoch, view) { return epoch === renderEpoch && S.view === view; }
function screenKey() { return [S.view, S.date, S.dayModule, S.weekModule, S.settingsModule].join('|'); }
async function render() {
  const epoch = ++renderEpoch;
  if (renderedScreenKey !== null) {
    const panel = document.querySelector('.module-screen');
    screenScrollPositions.set(renderedScreenKey, { page: window.scrollY, panel: panel?.scrollTop || 0 });
  }
  const targetScreenKey = screenKey();
  S.stale = false;
  document.querySelectorAll('#nav button').forEach(b => b.classList.toggle('active', b.dataset.view === S.view));
  const slide = S.slide; S.slide = null;
  try {
    if (S.view === 'day') await renderDay(epoch);
    else if (S.view === 'week') await renderWeek(epoch);
    else if (S.view === 'data') await renderData(epoch);
    else if (S.view === 'grades') {
      await ensureGradesModule();
      if (!renderIsCurrent(epoch, 'grades')) return;
      if (window.renderGradesScreen) await window.renderGradesScreen(epoch);
      else throw new Error('Grades screen could not load');
    }
    else await renderSettings(epoch);
    if (epoch !== renderEpoch) return;
    if (DEMO_MODE) lockDemoControls();
    if (slide) playSlide(slide);
    renderedScreenKey = targetScreenKey;
    const position = screenScrollPositions.get(targetScreenKey) || { page: 0, panel: 0 };
    window.scrollTo({ top: position.page, behavior: 'instant' });
    const panel = document.querySelector('.module-screen');
    if (panel) panel.scrollTop = position.panel;
  } catch (e) {
    if (epoch === renderEpoch && e.message !== 'Signed out') toast(e.message);
  }
}

function lockDemoControls() {
  document.querySelectorAll('#content input, #content select, #content textarea').forEach(control => { control.disabled = true; });
  document.querySelectorAll('#content button').forEach(button => {
    const navigation = button.matches('.module-card, .module-back, .datenav button, .chart-period button');
    if (!navigation && !button.hasAttribute('data-demo-preference')) button.disabled = true;
  });
}

function showLogin() { invalidateViews(); syncClient = null; $('boot-screen').hidden = true; document.body.classList.remove('app-active', 'module-open'); $('app').hidden = true; $('nav').hidden = true; $('login').hidden = false; }
function showApp() { document.body.classList.add('app-active'); $('login').hidden = true; $('app').hidden = false; $('nav').hidden = false; }

async function signOut() {
  try { await logout(); } catch { /* ignore */ }
  localSyncRequested = false;
  syncClient = null;
  localStorage.removeItem('sts-offline-user');
  offlineCryptoKey = null; offlineKeyUser = null; offlineEnabled = false; offlineSession = false;
  textCryptoKey = null; encryptionState = 0;
  decryptedTextCache.clear();
  showLogin();
}

let syncClient = null;
let localSyncRequested = false;
// Versioned URL, so a new build never loads a cached copy of sync.js.
function syncModuleUrl() { return `/sync.js?v=${encodeURIComponent(myBuild || 'dev')}`; }
// Local store: records are sealed with the device's offline key. Runs only when offline storage is on.
async function enableLocalSync() {
  if (!offlineEnabled || !offlineCryptoKey || !offlineUser) return;
  localSyncRequested = true;
  try {
    const { createSync } = await import(syncModuleUrl());
    const client = createSync({ url: '/sync.php', persist: true, seal: sealLocal, unseal: unsealLocal });
    await client.bindOwner(offlineUser);
    syncClient = client;
    await client.pollOnce();   // catch up from the stored cursor; a new store downloads everything
  } catch (error) {
    console.warn('Local sync unavailable', error);
  }
}
async function disableLocalSync() {
  try { if (syncClient) await syncClient.clearLocal(); } catch { /* nothing stored */ }
  syncClient = null;
  localSyncRequested = false;
  await initSyncCursor();
}
async function initSyncCursor() {
  try {
    const { createSync } = await import(syncModuleUrl());
    const client = createSync({ url: '/sync.php', persist: false });
    await client.setCursorToLatest();
    if (!localSyncRequested) syncClient = client;
  } catch (error) {
    if (!localSyncRequested) syncClient = null;
    console.warn('Sync unavailable; falling back to view refresh only.', error);
  }
}

async function start() {
  showApp();
  offlineSession = false;
  // Let the cursor request run alongside the first settings and Day reads.
  initSyncCursor();
  rollOverDay();
  let initialDayResponse = null;
  try {
    const initialDate = S.date;
    const settingsPromise = get({ view: 'settings' });
    // index.php always ships the module renderer. start() begins in app.js
    // before the later deferred module scripts have executed, so do not use
    // the renderer global here as a load-time feature check.
    const modernDay = !DEMO_MODE;
    const initialDayPromise = navigator.onLine && !modernDay
      ? rawGet({ view: 'day', date: initialDate })
      : Promise.resolve(null);
    // Start the module Day and module-settings reads with the account settings
    // request. Decrypt only after settings have unlocked the user's text key.
    const initialModulePromise = navigator.onLine && modernDay
      ? Promise.all([
          fetch(`/modules-view.php?${new URLSearchParams({ view: 'day', date: initialDate })}`, { credentials: 'same-origin', cache: 'no-store' }).then(handle),
          fetch(`/modules-view.php?${new URLSearchParams({ view: 'settings' })}`, { credentials: 'same-origin', cache: 'no-store' }).then(handle),
        ]).catch(error => {
          if (error.status === 401) throw error;
          console.warn('Initial module data prefetch failed; the Day view will retry.', error);
          return null;
        })
      : Promise.resolve(null);
    const [settings, dayResponse, moduleResponse] = await Promise.all([settingsPromise, initialDayPromise, initialModulePromise]);
    initialDayResponse = dayResponse;
    const initialLegacyPromise = modernDay && settings.lms?.enabled
      ? rawGet({ view: 'day', date: initialDate }).catch(() => null)
      : Promise.resolve(null);
    accountSettings = settings;
    setGradesNavigation(!!settings.grades?.enabled);
    offlineUser = String(settings.username || '');
    if (offlineUser) {
      localStorage.setItem('sts-offline-user', offlineUser);
      if (!offlineEnabled || offlineKeyUser !== offlineUser) {
        try { await unlockOfflineStorage(offlineUser); } catch { /* online use remains available if local unlock is cancelled */ }
      }
      if (offlineEnabled) storeOfflineView(JSON.stringify({ view: 'settings' }), settings).catch(() => {});
      if (offlineEnabled) enableLocalSync().catch(() => {});
    }
    S.rules = settings.rules;
    S.dayLayout = settings.day_layout === 'list' ? 'list' : 'modules';
    S.planLayout = settings.plan_layout === 'list' ? 'list' : 'modules';
    S.dayModuleLayouts = settings.day_module_layouts || {};
    S.planModuleLayouts = settings.plan_module_layouts || {};
    encryptionState = Number(settings.text_encryption_state) || 0;
    if (encryptionState > 0) {
      await unlockTextEncryption(settings);
      if ([2, 3].includes(encryptionState)) {
        await confirmEncryptionStepUp();
        await runEncryptionMigration(encryptionState);
        toast('The interrupted text-encryption migration has finished.');
      }
    }
    if (moduleResponse) {
      const [moduleDay, moduleSettings] = await Promise.all(moduleResponse.map(decryptModuleText));
      const generation = cacheGen;
      const moduleDayKey = new URLSearchParams({ view: 'day', date: initialDate }).toString();
      cacheModuleView(moduleDayKey, moduleDay, generation);
      cacheModuleView('view=settings', moduleSettings, generation);
      if (offlineEnabled) {
        storeOfflineView(`modules:${moduleDayKey}`, moduleDay).catch(() => {});
        storeOfflineView('modules:view=settings', moduleSettings).catch(() => {});
      }
    }
    if (modernDay && settings.lms?.enabled) {
      const legacyResponse = await initialLegacyPromise;
      if (legacyResponse) {
        const legacyDay = await transformTextFields(legacyResponse, decryptText);
        const legacyKey = JSON.stringify({ view: 'day', date: initialDate });
        viewCache.set(legacyKey, JSON.stringify(legacyDay));
        primedAt.set(legacyKey, Date.now());
        if (offlineEnabled) storeOfflineView(legacyKey, legacyDay).catch(() => {});
      }
    }
  } catch (e) {
    if (e.status === 401) { showLogin(); return; }
    if (encryptionState > 0 && (e.message.includes('passphrase') || e.message.includes('cancelled') || e.message.includes('Confirm your account'))) {
      showLogin(); $('login-msg').textContent = e.message; return;
    }
    throw e;
  }
  if (initialDayResponse) {
    const initialDay = await transformTextFields(initialDayResponse, decryptText);
    const dayKey = JSON.stringify({ view: 'day', date: S.date });
    viewCache.set(dayKey, JSON.stringify(initialDay));
    primedAt.set(dayKey, Date.now());
    if (offlineEnabled) storeOfflineView(dayKey, initialDay).catch(() => {});
  }
  await render();
  $('boot-screen').hidden = true;
  appReady = true;
  prefetchViews();
  const catchUp = () => catchUpModuleText();
  if ('requestIdleCallback' in window) requestIdleCallback(catchUp, { timeout: 2500 });
  else setTimeout(catchUp, 1000);
}

async function startDemo() {
  showApp();
  S.view = 'day';
  S.date = today();
  $('app').prepend(el('aside', { class: 'demo-banner', role: 'note' },
    el('div', { class: 'demo-banner-brand' },
      el('img', { src: '/strivetostride.png', alt: '' }),
      el('span', {}, el('strong', { text: 'Strive' }), el('small', { text: 'PERSONAL PLANNER' }))),
    el('div', { class: 'demo-banner-copy' },
      el('span', { class: 'demo-badge', text: 'READ-ONLY PREVIEW' }),
      el('p', { text: 'Explore a sample workspace. Your changes stay in this browser.' })),
    el('a', { href: 'index.php', class: 'demo-signin', text: 'Sign in' })));
  const [settings, day] = await Promise.all([
    get({ view: 'settings' }),
    get({ view: 'day', date: S.date }),
  ]);
  S.rules = settings.rules || [];
  const demoLayout = readDemoLayout();
  S.dayLayout = demoLayout.day || (settings.day_layout === 'list' ? 'list' : 'modules');
  S.planLayout = demoLayout.plan || (settings.plan_layout === 'list' ? 'list' : 'modules');
  S.dayModuleLayouts = demoLayout.dayModuleLayouts || settings.day_module_layouts || {};
  S.planModuleLayouts = demoLayout.planModuleLayouts || settings.plan_module_layouts || {};
  const dayKey = JSON.stringify({ view: 'day', date: S.date });
  viewCache.set(dayKey, JSON.stringify(day));
  primedAt.set(dayKey, Date.now());
  await render();
  $('boot-screen').hidden = true;
  appReady = true;
}

async function tryOfflineStart() {
  const username = localStorage.getItem('sts-offline-user');
  if (!username) return false;
  try {
    if (!await unlockOfflineStorage(username)) return false;
    offlineSession = true;
    showApp();
    enableLocalSync().catch(() => {});
    const settings = await get({ view: 'settings' });
    accountSettings = settings;
    S.rules = settings.rules || [];
    S.dayLayout = settings.day_layout === 'list' ? 'list' : 'modules';
    S.planLayout = settings.plan_layout === 'list' ? 'list' : 'modules';
    S.dayModuleLayouts = settings.day_module_layouts || {};
    S.planModuleLayouts = settings.plan_module_layouts || {};
    encryptionState = Number(settings.text_encryption_state) || 0;
    if (encryptionState > 0) await unlockTextEncryption(settings);
    await render();
    $('boot-screen').hidden = true;
    appReady = true;
    toast('Offline mode. Changes will sync when the connection returns.');
    return true;
  } catch (e) {
    showLogin();
    toast(e.message);
    return false;
  }
}

$('btn-login').onclick = async () => {
  try { await loginWithPasskey(); $('login-msg').textContent = ''; await start(); }
  catch (e) { $('login-msg').textContent = e.name === 'NotAllowedError' ? 'Cancelled' : e.message; }
};
$('register-toggle').onclick = () => {
  const panel = $('register-panel');
  panel.hidden = !panel.hidden;
  $('register-toggle').setAttribute('aria-expanded', String(!panel.hidden));
  $('register-toggle').textContent = panel.hidden ? 'Create an account' : 'Hide registration';
};
$('login-form').addEventListener('submit', async e => {
  e.preventDefault(); const form = e.currentTarget; const f = new FormData(form);
  try { await loginWithPassword(f.get('username'), f.get('password')); form.reset(); $('login-msg').textContent = ''; await start(); }
  catch (err) { $('login-msg').textContent = err.message; }
});
$('register-form').addEventListener('submit', async e => {
  e.preventDefault(); const form = e.currentTarget; const f = new FormData(form);
  try { await registerAccount(f.get('username'), f.get('password'), f.get('registration_code')); form.reset(); $('login-msg').textContent = ''; await start(); }
  catch (err) { $('login-msg').textContent = err.message; }
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape' && S.dayModule) { e.preventDefault(); leaveModule('day', S.dayModule); }
  else if (e.key === 'Escape' && S.weekModule) { e.preventDefault(); leaveModule('week', S.weekModule); }
  else if (e.key === 'Escape' && S.settingsModule) { e.preventDefault(); leaveModule('settings', S.settingsModule); }
});
function setGradesNavigation(enabled) {
  const button = document.querySelector('#nav [data-view="grades"]');
  if (button) button.hidden = !enabled;
}
let gradesModulePromise = null;
function ensureGradesModule() {
  if (window.renderGradesScreen && window.buildGradesSettingsPanel) return Promise.resolve();
  if (gradesModulePromise) return gradesModulePromise;
  gradesModulePromise = new Promise((resolve, reject) => {
    const script = document.createElement('script');
    script.src = `/grades.js?v=${encodeURIComponent(myBuild || 'current')}`;
    script.onload = () => window.renderGradesScreen && window.buildGradesSettingsPanel
      ? resolve() : reject(new Error('Grades module did not initialize'));
    script.onerror = () => { gradesModulePromise = null; reject(new Error('Could not load Grades')); };
    document.head.append(script);
  });
  return gradesModulePromise;
}
document.querySelectorAll('#nav button').forEach(b => b.addEventListener('click', () => {
  if (b.dataset.view === 'grades' && b.hidden) return;
  const order = ['day', 'week', 'grades', 'data', 'settings'];
  S.slide = b.dataset.view === S.view ? null : (order.indexOf(b.dataset.view) > order.indexOf(S.view) ? 'right' : 'left');
  S.generatedApiKey = null; S.view = b.dataset.view; S.addingGoal = false; S.dayModule = null; S.weekModule = null; S.settingsModule = null; render();
}));

// ---------- live updates ----------
const myBuild = document.querySelector('meta[name="build"]')?.content;

const typing = () => {
  const a = document.activeElement;
  return !!a && /^(INPUT|TEXTAREA)$/.test(a.tagName) && !['checkbox', 'button', 'submit'].includes(a.type);
};

function rollOverDay() {   // app left open past midnight: move to the new "today"
  const t = today();
  const changed = !!(S.lastToday && S.lastToday !== t && S.date === S.lastToday);
  if (changed) S.date = t;
  S.lastToday = t;
  return changed;
}

async function refreshNow() {
  if (typing()) { S.stale = true; return; }   // don't wipe what you're typing; retry after you tap away
  invalidateViews();
  await render();
}

let lastBuildCheck = 0;
let updateCheckInFlight = null;
function checkForUpdates() {
  if (updateCheckInFlight) return updateCheckInFlight;
  updateCheckInFlight = runUpdateCheck().finally(() => { updateCheckInFlight = null; });
  return updateCheckInFlight;
}
async function runUpdateCheck() {
  if (!appReady || $('app').hidden || !navigator.onLine) return;
  const foreground = !document.hidden && (typeof document.hasFocus !== 'function' || document.hasFocus());
  try {
    await flushTaskCompletions();
    // New app files: check every 10 minutes, not every poll.
    if (Date.now() - lastBuildCheck > 10 * 60 * 1000) {
      lastBuildCheck = Date.now();
      const p = await get({ view: 'ping' });
      if (myBuild && p.build && String(p.build) !== myBuild) {
        const last = Number(sessionStorage.getItem('reloadAt') || 0);
        if (foreground && !typing() && Date.now() - last > 60000) {
          sessionStorage.setItem('reloadAt', String(Date.now()));
          location.reload();
        }
        return;
      }
    }
    if (offlineEnabled && navigator.onLine) flushOfflineWrites().catch(() => {});
    // Changes since the last poll. No view request is made here.
    const touched = syncClient ? await syncClient.pollOnce() : new Set();
    if (touched.size || savedChangesPending) {
      if (!foreground || typing()) { S.stale = true; return; }
      S.stale = false;
      savedChangesPending = false;
      invalidateViews();
      await render();
    }
  } catch { /* offline or signed out */ }
}

let updateTimer = null;
function isForegroundTab() {
  return !document.hidden && (typeof document.hasFocus !== 'function' || document.hasFocus());
}
function scheduleUpdateCheck(delay = !navigator.onLine || $('app').hidden || !isForegroundTab() ? 60000 : 12000) {
  clearTimeout(updateTimer);
  updateTimer = setTimeout(async () => {
    if (rollOverDay()) await render();
    await checkForUpdates();
    scheduleUpdateCheck();
  }, delay);
}

let lastForegroundCheck = 0;
function handleForegroundChange() {
  const foreground = isForegroundTab() && !$('app').hidden;
  if (!foreground && navigator.onLine && appReady) flushTaskCompletions({ keepalive: true }).catch(() => {});
  scheduleUpdateCheck(foreground ? 12000 : 60000);
  if (!foreground || Date.now() - lastForegroundCheck < 2000) return;
  lastForegroundCheck = Date.now();
  if (rollOverDay()) { render(); return; }
  if (S.stale && !typing()) { S.stale = false; refreshNow(); }
  else checkForUpdates();
}
document.addEventListener('visibilitychange', handleForegroundChange);
window.addEventListener('pagehide', () => {
  if (navigator.onLine && appReady) flushTaskCompletions({ keepalive: true }).catch(() => {});
});
window.addEventListener('focus', handleForegroundChange);
window.addEventListener('blur', () => scheduleUpdateCheck(60000));
document.addEventListener('focusout', () => {
  setTimeout(() => { if (S.stale && !typing()) { S.stale = false; refreshNow(); } }, 150);
});

(async () => {
  if (DEMO_MODE) { try { await startDemo(); } catch (e) { toast(e.message); } return; }
  try { await start(); }
  catch { if (!await tryOfflineStart()) showLogin(); }
})();

window.addEventListener('online', () => {
  offlineSession = false;
  if (offlineEnabled) flushOfflineWrites().then(refreshNow).catch(() => {});
});

if ('serviceWorker' in navigator) {
  navigator.serviceWorker.register('/sw.js')
    .then(reg => {
      setInterval(() => reg.update().catch(() => {}), 60 * 60 * 1000);
      navigator.serviceWorker.ready.then(ready => {
        const worker = navigator.serviceWorker.controller || ready.active || reg.active;
        if (!worker) return;
        const urls = [...document.querySelectorAll('script[src], link[href], img[src]')]
          .map(node => node.src || node.href)
          .filter(url => {
            try {
              const asset = new URL(url);
              return asset.origin === location.origin && /\.(?:css|js|svg|webmanifest|png|ico|woff2?)$/i.test(asset.pathname);
            } catch { return false; }
          });
        worker.postMessage({ type: 'precache-assets', urls });
      });
    });
}

if (!DEMO_MODE) scheduleUpdateCheck();
