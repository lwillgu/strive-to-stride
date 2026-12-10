// Local-first sync client. Tabs read from IndexedDB; the server is polled every 12 seconds
// for changes since the last sequence number.
//
// Local cache encryption: each record's data is sealed with the device's offline key before it
// is stored, the same way the app seals its offline cache. The app passes in `seal` and `unseal`.
// Table and key stay readable so the store can be indexed; record contents do not.

const DB_NAME = 'strivetostride-sync';
const DB_VERSION = 1;
const ROWS = 'rows';
const META = 'meta';

function openDb() {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open(DB_NAME, DB_VERSION);
    req.onupgradeneeded = () => {
      const db = req.result;
      if (!db.objectStoreNames.contains(ROWS)) {
        const rows = db.createObjectStore(ROWS, { keyPath: 'k' });
        rows.createIndex('table', 'table', { unique: false });
      }
      if (!db.objectStoreNames.contains(META)) db.createObjectStore(META, { keyPath: 'k' });
    };
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
  });
}

// Stable key: table plus its key columns in sorted order.
function rowKey(table, key) {
  const sorted = {};
  for (const name of Object.keys(key).sort()) sorted[name] = key[name];
  return table + '|' + JSON.stringify(sorted);
}

function request(req) {
  return new Promise((resolve, reject) => {
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
  });
}

function finish(tx) {
  return new Promise((resolve, reject) => {
    tx.oncomplete = resolve;
    tx.onerror = () => reject(tx.error);
    tx.onabort = () => reject(tx.error);
  });
}

export function createSync({ url = 'sync.php', intervalMs = 12000, onChange = () => {}, persist = true, seal, unseal } = {}) {
  // persist: false keeps only the cursor in memory and stores no records.
  // The app uses that until offline storage is connected.
  if (persist && (typeof seal !== 'function' || typeof unseal !== 'function')) {
    throw new Error('createSync needs seal and unseal functions when persist is true.');
  }
  let memoryCursor = 0;

  let dbPromise = null;
  let timer = null;
  let running = false;
  const db = () => (dbPromise ||= openDb());

  async function getCursor() {
    if (!persist) return memoryCursor;
    const store = (await db()).transaction(META).objectStore(META);
    const row = await request(store.get('cursor'));
    return row ? row.seq : 0;
  }

  async function setCursor(seq) {
    if (!persist) { memoryCursor = seq; return; }
    const tx = (await db()).transaction(META, 'readwrite');
    tx.objectStore(META).put({ k: 'cursor', seq });
    await finish(tx);
  }

  // Seal everything first (encryption is async), then write in one transaction.
  async function applyChanges(changes) {
    if (!changes.length) return [];
    if (!persist) return [...new Set(changes.map(c => c.table))];
    const deletes = [];
    const writes = await Promise.all(changes.map(async change => {
      const k = rowKey(change.table, change.key);
      if (change.deleted) { deletes.push(k); return null; }
      return { k, table: change.table, key: change.key, sealed: await seal(change.data) };
    }));
    const tx = (await db()).transaction(ROWS, 'readwrite');
    const store = tx.objectStore(ROWS);
    for (const k of deletes) store.delete(k);
    for (const record of writes) if (record) store.put(record);
    await finish(tx);
    return [...new Set(changes.map(c => c.table))];
  }

  // Starts the cursor at the user's latest change, so only later changes are reported.
  async function setCursorToLatest() {
    const response = await fetch(`${url}?since=latest`, { credentials: 'same-origin', cache: 'no-store' });
    if (!response.ok) throw new Error(`Sync start failed with HTTP ${response.status}`);
    const body = await response.json();
    await setCursor(body.seq);
  }

  // Pulls pages until the server reports no more changes.
  async function pollOnce() {
    let since = await getCursor();
    const touched = new Set();
    while (true) {
      const response = await fetch(`${url}?since=${since}`, { credentials: 'same-origin', cache: 'no-store' });
      if (!response.ok) throw new Error(`Sync failed with HTTP ${response.status}`);
      const body = await response.json();
      const tables = await applyChanges(body.changes || []);
      tables.forEach(t => touched.add(t));
      since = body.seq;
      await setCursor(since);
      if (!body.has_more) break;
    }
    if (touched.size) onChange([...touched]);
    return touched;
  }

  // Reads one table from local storage and unseals each record. No server call.
  async function getTable(table) {
    const index = (await db()).transaction(ROWS).objectStore(ROWS).index('table');
    const rows = await request(index.getAll(table));
    return Promise.all(rows.map(row => unseal(row.sealed)));
  }

  // Ties the local store to one account. A different account on this device clears it first.
  async function bindOwner(owner) {
    if (!persist) return;
    const store = (await db()).transaction(META).objectStore(META);
    const current = await request(store.get('owner'));
    if (current && current.name === owner) return;
    await clearLocal();
    const tx = (await db()).transaction(META, 'readwrite');
    tx.objectStore(META).put({ k: 'owner', name: owner });
    await finish(tx);
  }

  // Clears all local data. Call on sign-out or when offline storage is turned off.
  async function clearLocal() {
    const tx = (await db()).transaction([ROWS, META], 'readwrite');
    tx.objectStore(ROWS).clear();
    tx.objectStore(META).clear();
    await finish(tx);
  }

  function start() {
    if (running) return;
    running = true;
    const tick = async () => {
      // Skip while the tab is hidden; catch up when it becomes visible.
      if (document.hidden) return;
      try {
        await pollOnce();
      } catch (error) {
        console.warn('Sync paused:', error.message);
      }
    };
    tick();
    timer = setInterval(tick, intervalMs);
    document.addEventListener('visibilitychange', tick);
  }

  function stop() {
    running = false;
    clearInterval(timer);
  }

  return { start, stop, pollOnce, setCursorToLatest, bindOwner, getTable, clearLocal };
}
