<?php
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';
use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthnException;

start_session();
$action = (string)($_GET['action'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'status') {
    json_out(['authenticated' => !empty($_SESSION['auth']) && (int)($_SESSION['user_id'] ?? 0) > 0, 'setup' => false]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST required'], 405);
require_same_origin();
$in = read_json();

function current_user_id(): int {
    return (int)($_SESSION['user_id'] ?? 0);
}
function user_by_login(string $login): ?array {
    $st = db()->prepare('SELECT id, username, password_hash, 1 AS account_match FROM users WHERE username = ? AND password_hash IS NOT NULL
                         UNION ALL
                         SELECT NULL, NULL, password_hash, 0 AS account_match FROM users WHERE password_hash IS NOT NULL LIMIT 1');
    $normalized = mb_strtolower(trim($login));
    $st->execute([$normalized]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function auth_client_ip(): string {
    return trusted_client_ip();
}
function login_throttle_key(string $login, string $scope = 'username'): string {
    $normalized = mb_strtolower(trim($login));
    $value = $scope === 'ip' ? auth_client_ip() : $normalized;
    return hash('sha256', 'login:' . $scope . "\0" . $value);
}
function login_throttle_keys(string $login): array {
    return [login_throttle_key($login, 'username'), login_throttle_key($login, 'ip')];
}
function enforce_login_throttle(string $key): void {
    $st = db()->prepare('SELECT locked_until > NOW() AS is_locked,
                                locked_until IS NOT NULL AND locked_until <= NOW() AS lock_expired
                         FROM auth_throttle WHERE throttle_key = ?');
    $st->execute([$key]);
    $state = $st->fetch(PDO::FETCH_ASSOC);
    if (!$state) return;
    if ((int)$state['is_locked'] === 1) json_out(['error' => 'Too many attempts. Try again later.'], 429);
    if ((int)$state['lock_expired'] === 1) db()->prepare('DELETE FROM auth_throttle WHERE throttle_key = ?')->execute([$key]);
}
function failed_login(string $key): void {
    $st = db()->prepare('SELECT failures, window_started < DATE_SUB(NOW(), INTERVAL 15 MINUTE) AS window_expired
                         FROM auth_throttle WHERE throttle_key = ?');
    $st->execute([$key]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || (int)$r['window_expired'] === 1) {
        db()->prepare('REPLACE INTO auth_throttle (throttle_key, failures, window_started, locked_until) VALUES (?,1,NOW(),NULL)')->execute([$key]);
        return;
    }
    $failures = (int)$r['failures'] + 1;
    $lock = $failures >= 8;
    db()->prepare('UPDATE auth_throttle SET failures = ?, locked_until = ' . ($lock ? 'DATE_ADD(NOW(), INTERVAL 15 MINUTE)' : 'NULL') . ' WHERE throttle_key = ?')->execute([$failures, $key]);
}
function clear_login_throttle(string $key): void {
    db()->prepare('DELETE FROM auth_throttle WHERE throttle_key = ?')->execute([$key]);
}

function stored_challenge(string $for): ByteBuffer {
    if (($_SESSION['challenge_for'] ?? '') !== $for) json_out(['error' => 'Authentication challenge expired'], 400);
    $c = new ByteBuffer(b64u_decode((string)($_SESSION['challenge'] ?? '')));
    unset($_SESSION['challenge'], $_SESSION['challenge_for']);
    return $c;
}
function finish_login(int $userId): void {
    session_regenerate_id(true);
    $q = db()->prepare('SELECT session_version FROM users WHERE id = ?');
    $q->execute([$userId]);
    $_SESSION['auth'] = true;
    $_SESSION['user_id'] = $userId;
    $_SESSION['session_version'] = (int)$q->fetchColumn();
    $_SESSION['auth_started_at'] = time();
    $_SESSION['last_activity_at'] = time();
}

try {
    switch ($action) {
        case 'register': {
            $configured = (string)(config()['registration_code'] ?? '');
            $code = (string)($in['registration_code'] ?? '');
            $username = mb_strtolower(trim((string)($in['username'] ?? '')));
            $password = (string)($in['password'] ?? '');
            if (strlen($configured) < 16) json_out(['error' => 'Registration code is not configured'], 503);
            if (strlen($code) > 1024) json_out(['error' => 'Invalid registration code'], 403);
            $registrationThrottle = login_throttle_key('registration', 'ip');
            enforce_login_throttle($registrationThrottle);
            if (!hash_equals($configured, $code)) { failed_login($registrationThrottle); json_out(['error' => 'Invalid registration code'], 403); }
            if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) json_out(['error' => 'Username must be 3–60 letters, numbers, dots, underscores, or hyphens'], 400);
            if (strlen($password) < 12 || strlen($password) > 1024) json_out(['error' => 'Password must be at least 12 characters'], 400);
            if (!defined('PASSWORD_ARGON2ID') && strlen($password) > 72) json_out(['error' => 'Password must not exceed 72 bytes on this server'], 400);
            $hash = password_hash($password, password_algorithm());
            $pdo = db();
            $st = $pdo->prepare('INSERT INTO users (username, password_hash, created_at) VALUES (?,?,NOW())');
            try {
                $pdo->beginTransaction();
                $st->execute([$username, $hash]);
                $newId = (int)$pdo->lastInsertId();
                $cat = $pdo->prepare('INSERT INTO categories (user_id, name, sort_order) VALUES (?,?,?)');
                foreach (['Groceries'=>1,'Dining out'=>2,'Gas'=>3,'Household'=>4,'Bills'=>5,'Entertainment'=>6,'Other'=>7] as $n => $order) $cat->execute([$newId, $n, $order]);
                $pdo->commit();
            }
            catch (PDOException $e) {
                if ((string)$e->getCode() === '23000') { if ($pdo->inTransaction()) $pdo->rollBack(); json_out(['error' => 'That username is already in use'], 409); }
                throw $e;
            }
            clear_login_throttle($registrationThrottle);
            finish_login($newId);
            json_out(['ok' => true]);
        }
        case 'login': {
            $login = mb_substr((string)($in['username'] ?? ''), 0, 60);
            $throttles = login_throttle_keys($login);
            foreach ($throttles as $throttle) enforce_login_throttle($throttle);
            $user = user_by_login((string)($in['username'] ?? ''));
            $passwordHash = (string)($user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
            $passwordOk = password_verify((string)($in['password'] ?? ''), $passwordHash);
            if (!$user || !(int)$user['account_match'] || !$user['password_hash'] || !$passwordOk) {
                foreach ($throttles as $throttle) failed_login($throttle);
                usleep(random_int(150000, 300000));
                json_out(['error' => 'Invalid username or password'], 401);
            }
            foreach ($throttles as $throttle) clear_login_throttle($throttle);
            if (password_needs_rehash((string)$user['password_hash'], password_algorithm())) {
                db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash((string)$in['password'], password_algorithm()), $user['id']]);
            }
            finish_login((int)$user['id']);
            json_out(['ok' => true]);
        }
        case 'password_change': {
            require_auth();
            $uid = current_user_id();
            $throttle = hash('sha256', "account-password-change\0" . $uid);
            enforce_login_throttle($throttle);
            $st = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
            $st->execute([$uid]);
            $oldHash = $st->fetchColumn();
            $current = (string)($in['current_password'] ?? '');
            $next = (string)($in['new_password'] ?? '');
            if ($oldHash && !password_verify($current, (string)$oldHash)) { failed_login($throttle); json_out(['error' => 'Current password is incorrect'], 403); }
            if (!$oldHash && (int)($_SESSION['security_confirmed_until'] ?? 0) < time()) json_out(['error' => 'Confirm with a passkey before setting a password'], 403);
            if (strlen($next) < 12 || strlen($next) > 1024 || (!defined('PASSWORD_ARGON2ID') && strlen($next) > 72)) json_out(['error' => 'Password must be at least 12 characters and no more than 72 bytes on this server'], 400);
            db()->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')->execute([password_hash($next, password_algorithm()), $uid]);
            $version = db()->prepare('SELECT session_version FROM users WHERE id = ?'); $version->execute([$uid]);
            $_SESSION['session_version'] = (int)$version->fetchColumn();
            clear_login_throttle($throttle);
            json_out(['ok' => true]);
        }
        case 'stepup_password': {
            require_auth();
            $uid = current_user_id();
            $throttle = hash('sha256', "security-stepup\0" . $uid);
            enforce_login_throttle($throttle);
            $st = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
            $st->execute([$uid]);
            $hash = $st->fetchColumn();
            if (!$hash || !password_verify((string)($in['password'] ?? ''), (string)$hash)) {
                failed_login($throttle);
                usleep(random_int(150000, 300000));
                json_out(['error' => 'Password verification failed'], 403);
            }
            clear_login_throttle($throttle);
            $_SESSION['security_confirmed_until'] = time() + 1800;
            json_out(['ok' => true]);
        }
        case 'stepup_options': {
            require_auth();
            $uid = current_user_id();
            $st = db()->prepare('SELECT credential_id FROM credentials WHERE user_id = ?');
            $st->execute([$uid]);
            $ids = array_map('b64u_decode', $st->fetchAll(PDO::FETCH_COLUMN));
            if (!$ids) json_out(['error' => 'No passkey is registered for this account'], 400);
            $w = webauthn();
            $args = $w->getGetArgs($ids, 60);
            $args->publicKey->userVerification = 'required';
            $_SESSION['stepup_user_id'] = $uid;
            $_SESSION['challenge'] = b64u_encode($w->getChallenge()->getBinaryString());
            $_SESSION['challenge_for'] = 'stepup';
            json_out(['publicKey' => $args->publicKey]);
        }
        case 'stepup_verify': {
            require_auth();
            $uid = current_user_id();
            if ((int)($_SESSION['stepup_user_id'] ?? 0) !== $uid) json_out(['error' => 'Passkey verification expired. Try again.'], 400);
            $id = b64u_encode(b64u_decode((string)($in['id'] ?? '')));
            $st = db()->prepare('SELECT * FROM credentials WHERE credential_id = ? AND user_id = ?');
            $st->execute([$id, $uid]);
            $credential = $st->fetch(PDO::FETCH_ASSOC);
            if (!$credential) json_out(['error' => 'Passkey does not belong to this account'], 403);
            $previous = (int)$credential['sign_count'];
            $w = webauthn();
            if (!$w->processGet(
                b64u_decode((string)($in['clientDataJSON'] ?? '')),
                b64u_decode((string)($in['authenticatorData'] ?? '')),
                b64u_decode((string)($in['signature'] ?? '')),
                $credential['public_key'], stored_challenge('stepup'), $previous > 0 ? $previous : null, true
            )) {
                throw new WebAuthnException('Invalid passkey assertion');
            }
            $new = $w->getSignatureCounter();
            db()->prepare('UPDATE credentials SET sign_count = ?, last_used_at = NOW() WHERE id = ?')->execute([$new !== null ? (int)$new : $previous, $credential['id']]);
            $_SESSION['security_confirmed_until'] = time() + 1800;
            unset($_SESSION['stepup_user_id']);
            json_out(['ok' => true]);
        }
        case 'delete_account': {
            require_auth();
            $uid = current_user_id();
            $throttle = hash('sha256', "account-delete\0" . $uid);
            enforce_login_throttle($throttle);
            $username = mb_strtolower(trim((string)($in['username'] ?? '')));
            $password = (string)($in['password'] ?? '');
            $st = db()->prepare('SELECT username, password_hash FROM users WHERE id = ?');
            $st->execute([$uid]);
            $user = $st->fetch(PDO::FETCH_ASSOC);
            if (!$user || !hash_equals((string)$user['username'], $username)) json_out(['error' => 'Username confirmation did not match'], 400);
            if (!$user['password_hash'] || !password_verify($password, (string)$user['password_hash'])) { failed_login($throttle); json_out(['error' => 'Current password is incorrect'], 403); }
            clear_login_throttle($throttle);
            delete_current_account($uid);
        }
        case 'delete_passkey_options': {
            require_auth();
            $uid = current_user_id();
            $st = db()->prepare('SELECT credential_id FROM credentials WHERE user_id = ?');
            $st->execute([$uid]);
            $ids = array_map('b64u_decode', $st->fetchAll(PDO::FETCH_COLUMN));
            if (!$ids) json_out(['error' => 'This account has no passkeys. Set a password first to delete it.'], 400);
            $w = webauthn();
            $args = $w->getGetArgs($ids, 60);
            $args->publicKey->userVerification = 'required';
            $_SESSION['delete_user_id'] = $uid;
            $_SESSION['challenge'] = b64u_encode($w->getChallenge()->getBinaryString());
            $_SESSION['challenge_for'] = 'delete';
            json_out(['publicKey' => $args->publicKey]);
        }
        case 'delete_passkey_verify': {
            require_auth();
            $uid = current_user_id();
            if ((int)($_SESSION['delete_user_id'] ?? 0) !== $uid) json_out(['error' => 'Deletion confirmation expired. Try again.'], 400);
            $st = db()->prepare('SELECT username FROM users WHERE id = ?');
            $st->execute([$uid]);
            $accountName = (string)$st->fetchColumn();
            if (!hash_equals($accountName, mb_strtolower(trim((string)($in['username'] ?? ''))))) json_out(['error' => 'Username confirmation did not match'], 400);
            $id = b64u_encode(b64u_decode((string)($in['id'] ?? '')));
            $st = db()->prepare('SELECT * FROM credentials WHERE credential_id = ? AND user_id = ?');
            $st->execute([$id, $uid]);
            $credential = $st->fetch(PDO::FETCH_ASSOC);
            if (!$credential) json_out(['error' => 'Passkey does not belong to this account'], 403);
            $w = webauthn();
            $previous = (int)$credential['sign_count'];
            if (!$w->processGet(
                b64u_decode((string)($in['clientDataJSON'] ?? '')),
                b64u_decode((string)($in['authenticatorData'] ?? '')),
                b64u_decode((string)($in['signature'] ?? '')),
                $credential['public_key'],
                stored_challenge('delete'),
                $previous > 0 ? $previous : null,
                true
            )) {
                throw new WebAuthnException('Invalid passkey assertion');
            }
            delete_current_account($uid);
        }
        case 'register_options': {
            require_auth();
            $uid = current_user_id();
            if ((int)($_SESSION['security_confirmed_until'] ?? 0) < time()) json_out(['error' => 'Confirm your account before adding a passkey'], 403);
            $user = db()->prepare('SELECT username, password_hash FROM users WHERE id = ?');
            $user->execute([$uid]);
            $userRow = $user->fetch(PDO::FETCH_ASSOC) ?: [];
            $username = (string)($userRow['username'] ?? '');
            if ($username === '') json_out(['error' => 'Account not found'], 401);
            if (empty($userRow['password_hash'])) json_out(['error' => 'Set an account password before adding a passkey'], 403);
            $_SESSION['reg_ok'] = true;
            $_SESSION['reg_user_id'] = $uid;
            $idsQ = db()->prepare('SELECT credential_id FROM credentials WHERE user_id = ?');
            $idsQ->execute([$uid]);
            $w = webauthn();
            $args = $w->getCreateArgs((string)$uid, $username, $username, 60, true, true, null, array_map('b64u_decode', $idsQ->fetchAll(PDO::FETCH_COLUMN)));
            $_SESSION['challenge'] = b64u_encode($w->getChallenge()->getBinaryString());
            $_SESSION['challenge_for'] = 'register';
            json_out(['publicKey' => $args->publicKey]);
        }
        case 'register_verify': {
            require_auth();
            $uid = current_user_id();
            if ((int)($_SESSION['security_confirmed_until'] ?? 0) < time()) json_out(['error' => 'Passkey enrollment confirmation expired; confirm again'], 403);
            if (empty($_SESSION['reg_ok']) || (int)($_SESSION['reg_user_id'] ?? 0) !== $uid) json_out(['error' => 'Not allowed'], 403);
            $data = webauthn()->processCreate(b64u_decode((string)($in['clientDataJSON'] ?? '')), b64u_decode((string)($in['attestationObject'] ?? '')), stored_challenge('register'), true);
            db()->prepare('INSERT INTO credentials (user_id, credential_id, public_key, sign_count, label) VALUES (?,?,?,?,?)')->execute([
                $uid, b64u_encode($data->credentialId), $data->credentialPublicKey, (int)($data->signatureCounter ?? 0), mb_substr((string)($in['label'] ?? 'Passkey'), 0, 100),
            ]);
            unset($_SESSION['reg_ok'], $_SESSION['reg_user_id']);
            json_out(['ok' => true]);
        }
        case 'login_options': {
            $passkeyThrottle = login_throttle_key('passkey', 'ip');
            enforce_login_throttle($passkeyThrottle);
            $w = webauthn();
            $args = $w->getGetArgs([], 60);
            $args->publicKey->userVerification = 'required';
            $_SESSION['challenge'] = b64u_encode($w->getChallenge()->getBinaryString());
            $_SESSION['challenge_for'] = 'login';
            json_out(['publicKey' => $args->publicKey]);
        }
        case 'login_verify': {
            $passkeyThrottle = login_throttle_key('passkey', 'ip');
            enforce_login_throttle($passkeyThrottle);
            $id = b64u_encode(b64u_decode((string)($in['id'] ?? '')));
            $st = db()->prepare('SELECT * FROM credentials WHERE credential_id = ?');
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                failed_login($passkeyThrottle);
                usleep(random_int(150000, 300000));
                json_out(['error' => 'Passkey verification failed'], 401);
            }
            $w = webauthn();
            $prev = (int)$row['sign_count'];
            try {
                if (!$w->processGet(b64u_decode((string)($in['clientDataJSON'] ?? '')), b64u_decode((string)($in['authenticatorData'] ?? '')), b64u_decode((string)($in['signature'] ?? '')), $row['public_key'], stored_challenge('login'), $prev > 0 ? $prev : null, true)) {
                    throw new WebAuthnException('Invalid passkey assertion');
                }
            } catch (WebAuthnException $e) {
                failed_login($passkeyThrottle);
                throw $e;
            }
            clear_login_throttle($passkeyThrottle);
            $new = $w->getSignatureCounter();
            db()->prepare('UPDATE credentials SET sign_count = ?, last_used_at = NOW() WHERE id = ?')->execute([$new !== null ? (int)$new : $prev, $row['id']]);
            finish_login((int)$row['user_id']);
            json_out(['ok' => true]);
        }
        case 'logout':
            $_SESSION = [];
            if (ini_get('session.use_cookies')) setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
            session_destroy();
            json_out(['ok' => true]);
        default: json_out(['error' => 'Unknown action'], 400);
    }
} catch (WebAuthnException $e) {
    json_out(['error' => 'Passkey verification failed'], 400);
} catch (Throwable $e) {
    error_log($e->getMessage());
    json_out(['error' => 'Server error'], 500);
}

function delete_current_account(int $uid): never {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM meta WHERE k = ?')->execute(['data_version_' . $uid]);
        $pdo->prepare('DELETE FROM expenses WHERE user_id = ?')->execute([$uid]);
        $st = $pdo->prepare('DELETE FROM users WHERE id = ?');
        $st->execute([$uid]);
        if ($st->rowCount() !== 1) throw new RuntimeException('Account no longer exists');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) setcookie(session_name(), '', [
        'expires' => time() - 42000, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
    ]);
    session_destroy();
    json_out(['ok' => true]);
}
