<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/db.php';

date_default_timezone_set((string)(config()['timezone'] ?? 'UTC'));

use lbuchs\WebAuthn\WebAuthn;

const SESSION_IDLE_DAYS = 7;
const SESSION_MAX_AGE_DAYS = 45;
// Retain session files only as long as the maximum authenticated session age.
const SESSION_DAYS = SESSION_MAX_AGE_DAYS;

function password_algorithm() {
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
}

function is_trusted_proxy_ip(string $ip, mixed $trusted): bool {
    if (!is_array($trusted)) return false;
    $packedIp = @inet_pton($ip);
    if ($packedIp === false) return false;
    foreach ($trusted as $entry) {
        if (!is_string($entry)) continue;
        if ($entry === $ip) return true;
        [$network, $prefixText] = array_pad(explode('/', $entry, 2), 2, null);
        if ($prefixText === null || !ctype_digit($prefixText)) continue;
        $packedNetwork = @inet_pton($network);
        if ($packedNetwork === false || strlen($packedNetwork) !== strlen($packedIp)) continue;
        $prefix = (int)$prefixText;
        if ($prefix < 0 || $prefix > strlen($packedIp) * 8) continue;
        $whole = intdiv($prefix, 8); $bits = $prefix % 8;
        if (substr($packedIp, 0, $whole) !== substr($packedNetwork, 0, $whole)) continue;
        if ($bits === 0 || (ord($packedIp[$whole]) >> (8 - $bits)) === (ord($packedNetwork[$whole]) >> (8 - $bits))) return true;
    }
    return false;
}

function trusted_client_ip(): string {
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (is_trusted_proxy_ip($remote, config()['trusted_proxies'] ?? [])) {
        $candidate = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP)) return $candidate;
    }
    return $remote;
}

function start_session(bool $readOnly = false): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $maxAge = SESSION_MAX_AGE_DAYS * 86400;
    $idleLimit = SESSION_IDLE_DAYS * 86400;
    ini_set('session.gc_maxlifetime', (string)$maxAge);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $sessionPath = (string)(config()['session_path'] ?? (__DIR__ . '/../sessions'));
    if (!is_dir($sessionPath)) @mkdir($sessionPath, 0700, true);
    if (is_dir($sessionPath)) @chmod($sessionPath, 0700);
    session_save_path($sessionPath);
    session_name('__Host-strivetostride');
    session_set_cookie_params([
        'lifetime' => $idleLimit, 'path' => '/',
        'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
    ]);
    // Open writable briefly so activity timestamps can enforce idle expiry on
    // the server, including requests that otherwise use read-only auth.
    session_start();
    if (!empty($_SESSION['auth'])) {
        $now = time();
        $authenticatedAt = (int)($_SESSION['auth_started_at'] ?? 0);
        $lastActivity = (int)($_SESSION['last_activity_at'] ?? 0);

        // Sessions created before this policy have no trustworthy age markers.
        // Expire them once so every active session starts with both timestamps.
        if ($authenticatedAt < 1 || $lastActivity < 1
            || ($now - $lastActivity) >= $idleLimit
            || ($now - $authenticatedAt) >= $maxAge) {
            $_SESSION = [];
            session_regenerate_id(true);
        } else {
            // Persist activity at most once per minute to avoid rewriting the
            // session file on every background poll.
            if (($now - $lastActivity) >= 60) {
                $_SESSION['last_activity_at'] = $now;
            }
            $absoluteExpiry = $authenticatedAt + $maxAge;
            setcookie(session_name(), session_id(), [
                'expires' => min($now + $idleLimit, $absoluteExpiry), 'path' => '/',
                'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
            ]);
        }
    }
    if ($readOnly && session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

function json_out(array $data, int $code = 200): never {
    if ($code < 400 && isset($GLOBALS['return_day_date']) && !isset($data['view'])) {
        try { $data['view'] = day_view_payload($GLOBALS['return_day_date']); }
        catch (Throwable $e) { error_log('Could not build day view: ' . $e->getMessage()); }
    }
    $mutation = $GLOBALS['client_mutation_context'] ?? null;
    if (is_array($mutation)) {
        try {
            if ($code < 400) {
                $q = db()->prepare('UPDATE client_mutations SET response_json = ? WHERE user_id = ? AND mutation_id = ? AND response_json IS NULL');
                $q->execute([json_encode($data, JSON_UNESCAPED_SLASHES), $mutation['uid'], $mutation['id']]);
            } else {
                $q = db()->prepare('DELETE FROM client_mutations WHERE user_id = ? AND mutation_id = ? AND response_json IS NULL');
                $q->execute([$mutation['uid'], $mutation['id']]);
            }
        } catch (Throwable $e) { error_log('Could not update client mutation response: ' . $e->getMessage()); }
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Strict-Transport-Security: max-age=31536000');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function require_auth(bool $readOnly = false): void {
    // Keep the session writable through validation so an expired session can
    // actually be cleared before read-only endpoints release its file lock.
    start_session();
    if (empty($_SESSION['auth']) || (int)($_SESSION['user_id'] ?? 0) < 1) json_out(['error' => 'auth required'], 401);
    $st = db()->prepare('SELECT id, username, (password_hash IS NOT NULL) AS has_password, day_layout, plan_layout, day_module_order, plan_module_order, day_module_layouts, plan_module_layouts, week_starts_on, external_api_enabled, (external_api_key_hash IS NOT NULL) AS external_api_configured, text_encryption_state, text_encryption_salt, text_encryption_check, session_version, data_version FROM users WHERE id = ?');
    $st->execute([(int)$_SESSION['user_id']]);
    $row = $st->fetch();
    if ($row) $GLOBALS['auth_user_row'] = $row;   // reused by api.php, helpers.php, and week_start() instead of re-querying
    if ($row && (int)($_SESSION['session_version'] ?? 0) !== (int)$row['session_version']) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
        json_out(['error' => 'session expired; sign in again'], 401);
    }
    if (!$row) {
        $_SESSION = [];
        session_regenerate_id(true);
        json_out(['error' => 'auth required'], 401);
    }
    if ($readOnly && session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

function read_json(): array {
    $raw = file_get_contents('php://input', false, null, 0, 1048577) ?: '';
    if (strlen($raw) > 1048576) json_out(['error' => 'request too large'], 413);
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

function require_same_origin(): void {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '' || !hash_equals('https://' . (string)config()['rp_id'], $origin)) {
        json_out(['error' => 'bad origin'], 403);
    }
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        json_out(['error' => 'bad content type'], 415);
    }
}



function auth_user_id(): int {
    $id = (int)($_SESSION['user_id'] ?? 0);
    if ($id < 1) json_out(['error' => 'auth required'], 401);
    return $id;
}

function b64u_encode(string $s): string {
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64u_decode(string $s): string {
    $s = strtr($s, '-_', '+/');
    return base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4), true) ?: '';
}

function webauthn(): WebAuthn {
    $c = config();
    return new WebAuthn($c['rp_name'], $c['rp_id'], ['none'], true);
}

function has_credentials(): bool {
    $st = db()->prepare('SELECT COUNT(*) FROM credentials WHERE user_id = ?');
    $st->execute([auth_user_id()]);
    return (int)$st->fetchColumn() > 0;
}
