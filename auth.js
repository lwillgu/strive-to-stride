const b64uToBuf = s => {
  s = s.replace(/-/g, '+').replace(/_/g, '/');
  s += '='.repeat((4 - (s.length % 4)) % 4);
  const bin = atob(s), u = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) u[i] = bin.charCodeAt(i);
  return u.buffer;
};

const bufToB64u = b => {
  let s = '';
  for (const x of new Uint8Array(b)) s += String.fromCharCode(x);
  return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
};

async function api(action, body) {
  const opts = body === undefined
    ? { credentials: 'same-origin' }
    : { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body) };
  const r = await fetch('/auth.php?action=' + action, opts);
  const j = await r.json().catch(() => ({}));
  if (!r.ok) throw new Error(j.error || 'HTTP ' + r.status);
  return j;
}

async function registerPasskey(label = 'This device') {
  const { publicKey } = await api('register_options', {});
  publicKey.challenge = b64uToBuf(publicKey.challenge);
  publicKey.user.id = b64uToBuf(publicKey.user.id);
  (publicKey.excludeCredentials || []).forEach(c => (c.id = b64uToBuf(c.id)));
  const cred = await navigator.credentials.create({ publicKey });
  return api('register_verify', {
    label,
    clientDataJSON: bufToB64u(cred.response.clientDataJSON),
    attestationObject: bufToB64u(cred.response.attestationObject),
  });
}

async function loginWithPasskey() {
  const { publicKey } = await api('login_options', {});
  publicKey.challenge = b64uToBuf(publicKey.challenge);
  (publicKey.allowCredentials || []).forEach(c => (c.id = b64uToBuf(c.id)));
  const cred = await navigator.credentials.get({ publicKey });
  return api('login_verify', {
    id: cred.id,
    clientDataJSON: bufToB64u(cred.response.clientDataJSON),
    authenticatorData: bufToB64u(cred.response.authenticatorData),
    signature: bufToB64u(cred.response.signature),
  });
}

const loginWithPassword = (username, password) => api('login', { username, password });
const changePassword = (currentPassword, newPassword) => api('password_change', { current_password: currentPassword, new_password: newPassword });
const registerAccount = (username, password, registrationCode) => api('register', { username, password, registration_code: registrationCode });
const deleteAccountWithPassword = (username, password) => api('delete_account', { username, password });
async function deleteAccountWithPasskey(username) {
  const { publicKey } = await api('delete_passkey_options', {});
  publicKey.challenge = b64uToBuf(publicKey.challenge);
  (publicKey.allowCredentials || []).forEach(c => (c.id = b64uToBuf(c.id)));
  const cred = await navigator.credentials.get({ publicKey });
  return api('delete_passkey_verify', {
    username,
    id: cred.id,
    clientDataJSON: bufToB64u(cred.response.clientDataJSON),
    authenticatorData: bufToB64u(cred.response.authenticatorData),
    signature: bufToB64u(cred.response.signature),
  });
}
async function verifySecurityWithPasskey() {
  const { publicKey } = await api('stepup_options', {});
  publicKey.challenge = b64uToBuf(publicKey.challenge);
  (publicKey.allowCredentials || []).forEach(c => (c.id = b64uToBuf(c.id)));
  const cred = await navigator.credentials.get({ publicKey });
  return api('stepup_verify', {
    id: cred.id,
    clientDataJSON: bufToB64u(cred.response.clientDataJSON),
    authenticatorData: bufToB64u(cred.response.authenticatorData),
    signature: bufToB64u(cred.response.signature),
  });
}
const logout = () => api('logout', {});
