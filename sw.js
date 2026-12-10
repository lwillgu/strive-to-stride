const CACHE = 'strivetostride-shell-v16';

self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', e => {
  e.waitUntil(
    caches.keys()
      .then(keys => Promise.all(keys.filter(k => k !== CACHE).map(k => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

async function store(request, pathname, response) {
  const cache = await caches.open(CACHE);
  for (const k of await cache.keys()) {
    if (new URL(k.url).pathname === pathname) await cache.delete(k);   // drop older versions of this file
  }
  await cache.put(request, response);
}

async function precacheAssets(urls) {
  const cache = await caches.open(CACHE);
  const assets = [...new Set(urls)].map(raw => new URL(raw, location.origin))
    .filter(url => url.origin === location.origin && /\.(?:css|js|svg|webmanifest|png|ico|woff2?)$/i.test(url.pathname));
  await Promise.all(assets.map(async url => {
    const request = new Request(url.href, { credentials: 'same-origin' });
    if (await cache.match(request)) return;
    try {
      const response = await fetch(request);
      if (response.ok) await store(request, url.pathname, response.clone());
    } catch { /* keep the app usable if an asset cannot be warmed offline */ }
  }));
}

self.addEventListener('message', e => {
  if (e.data?.type !== 'precache-assets' || !Array.isArray(e.data.urls)) return;
  e.waitUntil(precacheAssets(e.data.urls));
});

self.addEventListener('fetch', e => {
  const u = new URL(e.request.url);
  if (e.request.method === 'GET' && u.origin === location.origin && e.request.mode === 'navigate') {
    e.respondWith((async () => {
      const cache = await caches.open(CACHE);
      try {
        const response = await fetch(e.request);
        if (response.ok) await store(new Request(u.href), u.pathname, response.clone());
        return response;
      } catch {
        return (await cache.match(e.request, { ignoreSearch: true })) || Response.error();
      }
    })());
    return;
  }
  // API and authentication responses stay network-only; cached app data is separately encrypted in IndexedDB.
  if (e.request.method !== 'GET' || u.origin !== location.origin || !/\.(?:css|js|svg|webmanifest|png|ico|woff2?)$/i.test(u.pathname)) return;
  e.respondWith((async () => {
    const cache = await caches.open(CACHE);
    const cached = await cache.match(e.request);
    if (cached) return cached;

    try {
      const response = await fetch(e.request);
      if (response.ok) await store(e.request, u.pathname, response.clone());
      return response;
    } catch {
      // If a newly versioned asset is unavailable offline, fall back to the
      // last cached version of that file.
      return (await cache.match(e.request, { ignoreSearch: true })) || Response.error();
    }
  })());
});
