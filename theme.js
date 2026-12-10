(function () {
  const demo = document.documentElement.dataset.demo === 'true';
  const readStored = (key, allowed, fallback) => {
    try {
      const value = localStorage.getItem(key);
      return allowed.includes(value) ? value : fallback;
    } catch { return fallback; }
  };
  const readPreference = () => demo
    ? readStored('sts-demo-theme', ['light', 'dark', 'system'], 'dark')
    : (document.cookie.match(/(?:^|; )theme=(light|dark|system)/) || [])[1] || 'dark';
  const systemTheme = () => window.matchMedia?.('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
  const read = () => readPreference() === 'system' ? systemTheme() : readPreference();
  const readPalette = () => demo
    ? readStored('sts-demo-palette', ['blue', 'fall', 'minimal'], 'blue')
    : (document.cookie.match(/(?:^|; )palette=(blue|fall|minimal)/) || [])[1] || 'blue';
  const readEink = () => demo
    ? readStored('sts-demo-eink', ['on', 'off'], 'off') === 'on'
    : (document.cookie.match(/(?:^|; )eink=(on|off)/) || [])[1] === 'on';
  const apply = (t, p, eink) => {
    document.documentElement.dataset.theme = t;
    document.documentElement.dataset.palette = p;
    document.documentElement.dataset.display = eink ? 'eink' : 'standard';
    const m = document.querySelector('meta[name="theme-color"]');
    if (m) m.content = eink ? (t === 'light' ? '#ffffff' : '#000000') : p === 'fall'
      ? (t === 'light' ? '#f5d1ac' : '#25160f')
      : p === 'minimal'
      ? (t === 'light' ? '#f7f7f5' : '#121212')
      : (t === 'light' ? '#b9f0e8' : '#0d1b2a');
    const status = document.querySelector('meta[name="apple-mobile-web-app-status-bar-style"]');
    if (status) status.content = t === 'light' ? 'default' : 'black-translucent';
  };
  window.getTheme = read;
  window.getThemePreference = readPreference;
  window.getPalette = readPalette;
  window.getEinkDisplay = readEink;
  window.setTheme = t => {
    t = ['light', 'dark', 'system'].includes(t) ? t : 'dark';
    if (demo) {
      try { localStorage.setItem('sts-demo-theme', t); } catch { /* preference remains active until reload */ }
    } else {
      document.cookie = 'theme=' + t + '; Max-Age=31536000; Path=/; SameSite=Lax; Secure';
    }
    apply(read(), readPalette(), readEink());
  };
  window.setPalette = p => {
    p = p === 'fall' || p === 'minimal' ? p : 'blue';
    if (demo) {
      try { localStorage.setItem('sts-demo-palette', p); } catch { /* preference remains active until reload */ }
    } else {
      document.cookie = 'palette=' + p + '; Max-Age=31536000; Path=/; SameSite=Lax; Secure';
    }
    apply(read(), p, readEink());
  };
  window.setEinkDisplay = enabled => {
    const value = enabled ? 'on' : 'off';
    if (demo) {
      try { localStorage.setItem('sts-demo-eink', value); } catch { /* preference remains active until reload */ }
    } else {
      document.cookie = 'eink=' + value + '; Max-Age=31536000; Path=/; SameSite=Lax; Secure';
    }
    apply(read(), readPalette(), enabled);
  };
  const media = window.matchMedia?.('(prefers-color-scheme: light)');
  const followSystem = () => { if (readPreference() === 'system') apply(read(), readPalette(), readEink()); };
  if (media?.addEventListener) media.addEventListener('change', followSystem);
  else media?.addListener?.(followSystem);
  apply(read(), readPalette(), readEink());
})();
