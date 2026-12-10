<?php
declare(strict_types=1);
header('Cache-Control: no-cache, must-revalidate');
header('Strict-Transport-Security: max-age=31536000');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'");
$ver = static fn(string $f): int => (int)@filemtime(__DIR__ . '/' . $f);
$demoMode = defined('STRIVE_DEMO_MODE') && STRIVE_DEMO_MODE === true;
$build = 0;
foreach (['index.php', 'app.js', 'app.css', 'auth.js', 'grades.js', 'grades-api.php', 'module-settings.js', 'module-day.js', 'module-plan.js', 'module-data.js', 'sync.js', 'theme.js', 'eink.js', 'eink.css'] as $asset) {
  $build = max($build, (int)@filemtime(__DIR__ . '/' . $asset));
}
$scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
$appPath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
if ($appPath === '.' || $appPath === '/') $appPath = '';
$readApi = $appPath . ($demoMode ? '/demo-api.php' : '/api.php');
?>
<!doctype html>
<html lang="en"<?= $demoMode ? ' data-demo="true"' : '' ?>>
<head>
  <meta name="format-detection" content="telephone=no, date=no, address=no, email=no">
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>Strive</title>
  <meta name="build" content="<?= $build ?>">
  <link rel="manifest" href="/manifest.webmanifest">
  <link rel="stylesheet" href="/app.css?v=<?= $ver('app.css') ?>">
  <?php if (!$demoMode): ?><link rel="preload" href="/auth.js?v=<?= $ver('auth.js') ?>" as="script"><?php endif; ?>
  <link rel="preload" href="/app.js?v=<?= $ver('app.js') ?>" as="script">
  <meta name="theme-color" content="#0d1b2a">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <meta name="apple-mobile-web-app-title" content="Strive">
  <script src="/theme.js?v=<?= $ver('theme.js') ?>"></script>
  <link rel="icon" type="image/png" href="/strivetostride.png">
  <link rel="apple-touch-icon" href="/strivetostride.png">
</head>
<body data-demo="<?= $demoMode ? 'true' : 'false' ?>" data-read-api="<?= htmlspecialchars($readApi, ENT_QUOTES, 'UTF-8') ?>">
  <div id="boot-screen" role="status" aria-live="polite" aria-label="Loading Strive">
    <img src="/strivetostride.png" alt="">
    <span>Strive</span>
    <i aria-hidden="true"></i>
  </div>
  <main>
    <section id="login" class="login-shell" hidden>
      <div class="login-story">
        <div class="login-brand">
          <img src="/strivetostride.png" alt="">
          <span><strong>Strive</strong><small>PERSONAL PLANNER</small></span>
        </div>
        <p class="eyebrow">A CALMER WAY TO PLAN</p>
        <h1>Make room<br>for what matters.</h1>
        <p class="login-intro">Bring your tasks, goals, spending, and weekly plans into one clear space. Small steps add up.</p>
        <div class="login-highlights" aria-label="What you can do in Strive">
          <span><b>01</b> Focus on today</span>
          <span><b>02</b> Plan your week</span>
          <span><b>03</b> See your progress</span>
        </div>
      </div>
      <div class="login-panel">
        <p class="eyebrow">YOUR WORKSPACE</p>
        <h2>Welcome back</h2>
        <button id="btn-login" class="primary big login-passkey" type="button">Sign in with a passkey</button>
        <p class="muted login-hint">Use Face ID, Touch ID, or your device screen lock.</p>
        <div class="login-divider"><span>or use your password</span></div>
        <form id="login-form">
          <label class="field">Username<input name="username" autocomplete="username" required maxlength="60"></label>
          <label class="field">Password<input name="password" type="password" autocomplete="current-password" required></label>
          <button class="big login-submit" type="submit">Sign in</button>
        </form>
        <div class="login-register"><span>New to Strive?</span>
          <button id="register-toggle" type="button" class="link register-toggle" aria-expanded="false" aria-controls="register-panel">Create an account</button>
        </div>
        <div id="register-panel" hidden>
          <p class="muted">You need a registration code from the account owner.</p>
          <form id="register-form">
            <label class="field">Username<input name="username" autocomplete="username" required minlength="3" maxlength="60" pattern="[A-Za-z0-9._-]+"></label>
            <label class="field">Password (12 characters minimum)<input name="password" type="password" autocomplete="new-password" required minlength="12"></label>
            <label class="field">Registration code<input name="registration_code" type="password" autocomplete="off" required></label>
            <button class="primary big" type="submit">Create account</button>
          </form>
        </div>
        <p id="login-msg" class="msg" role="alert" aria-live="polite"></p>
        <a class="login-demo-link" href="demo.php">Explore the read-only demo <span aria-hidden="true">→</span></a>
      </div>
    </section>
    <section id="app" hidden>
      <div id="content"></div>
    </section>
  </main>
  <nav id="nav" hidden>
    <div class="nav-brand"><img src="/strivetostride.png" alt=""><span>Strive<small>PERSONAL PLANNER</small></span></div>
    <button data-view="day">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
      <span>Day</span>
    </button>
    <button data-view="week">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
      <span>Plan</span>
    </button>
    <button data-view="grades" hidden>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19V5M4 19h16"/><path d="m7 15 4-4 3 2 5-6"/><circle cx="19" cy="7" r="1"/></svg>
      <span>Grades</span>
    </button>
    <button data-view="data">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19V5M4 19h17"/><path d="M7 15h2v2H7zM12 10h2v7h-2zM17 6h2v11h-2z"/></svg>
      <span>Data</span>
    </button>
    <button data-view="settings">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6"/></svg>
      <span>Settings</span>
    </button>
  </nav>
  <div id="toast" role="status" aria-live="polite"></div>
  <?php if (!$demoMode): ?><script defer src="/auth.js?v=<?= $ver('auth.js') ?>"></script><?php endif; ?>
  <script defer src="/app.js?v=<?= $ver('app.js') ?>"></script>
  <script defer src="/module-settings.js?v=<?= $ver('module-settings.js') ?>"></script>
  <script defer src="/module-day.js?v=<?= $ver('module-day.js') ?>"></script>
  <script defer src="/module-plan.js?v=<?= $ver('module-plan.js') ?>"></script>
  <script defer src="/module-data.js?v=<?= $ver('module-data.js') ?>"></script>
</body>
</html>
