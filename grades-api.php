<?php
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';
require __DIR__ . '/../../src/helpers.php';

require_auth(true);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

const GRADES_DEFAULT_SCALE = [
    ['letter' => 'A', 'min_percent' => 90, 'points' => 4.0],
    ['letter' => 'A-', 'min_percent' => 87, 'points' => 3.7],
    ['letter' => 'B+', 'min_percent' => 83, 'points' => 3.3],
    ['letter' => 'B', 'min_percent' => 80, 'points' => 3.0],
    ['letter' => 'B-', 'min_percent' => 77, 'points' => 2.7],
    ['letter' => 'C+', 'min_percent' => 73, 'points' => 2.3],
    ['letter' => 'C', 'min_percent' => 70, 'points' => 2.0],
    ['letter' => 'C-', 'min_percent' => 67, 'points' => 1.7],
    ['letter' => 'D+', 'min_percent' => 63, 'points' => 1.3],
    ['letter' => 'D', 'min_percent' => 60, 'points' => 1.0],
    ['letter' => 'D-', 'min_percent' => 57, 'points' => 0.7],
    ['letter' => 'F', 'min_percent' => 0, 'points' => 0.0],
];

function grades_fail(string $message, int $status = 400): never { json_out(['error' => $message], $status); }
function grades_settings(PDO $pdo, int $uid): array {
    $q = $pdo->prepare('SELECT * FROM grades_settings WHERE user_id = ?');
    $q->execute([$uid]);
    return $q->fetch() ?: [];
}
function grades_scale(?string $raw): array {
    $scale = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($scale) && count($scale) ? $scale : GRADES_DEFAULT_SCALE;
}
function grades_token_key(): string {
    $hex = (string)(config()['grades_token_key'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/i', $hex)) throw new RuntimeException('Canvas token encryption is not configured. Add a private 64-character grades_token_key to config.php.');
    return hex2bin($hex);
}
function grades_encrypt_token(string $token): string {
    $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt($token, 'aes-256-gcm', grades_token_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if (!is_string($cipher)) throw new RuntimeException('Could not encrypt the Canvas token');
    return rtrim(strtr(base64_encode($iv . $tag . $cipher), '+/', '-_'), '=');
}
function grades_decrypt_token(string $blob): string {
    $raw = base64_decode(strtr($blob, '-_', '+/'), true);
    if (!is_string($raw) || strlen($raw) < 29) throw new RuntimeException('Stored Canvas token could not be read');
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', grades_token_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if (!is_string($plain)) throw new RuntimeException('Canvas token could not be decrypted; check grades_token_key in config.php');
    return $plain;
}
function grades_canvas_host(string $base): array {
    $p = parse_url(trim($base));
    if (!is_array($p) || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host'])
        || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
        || (isset($p['port']) && (int)$p['port'] !== 443)
        || !in_array((string)($p['path'] ?? ''), ['', '/'], true)) {
        grades_fail('Enter your Canvas school URL using HTTPS, such as https://school.instructure.com');
    }
    $host = strtolower(rtrim((string)$p['host'], '.'));
    if (filter_var($host, FILTER_VALIDATE_IP) || $host === 'localhost' || !preg_match('/^(?=.{1,253}$)[a-z0-9.-]+$/', $host)) {
        grades_fail('Enter a public Canvas hostname, not an IP address');
    }
    $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
    $ips = [];
    foreach ($records as $record) {
        $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
        if ($ip === '') continue;
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            grades_fail('Canvas URL resolved to a non-public address');
        }
        $ips[] = $ip;
    }
    if (!$ips) grades_fail('Could not resolve the Canvas school URL');
    return ['host' => $host, 'ips' => array_values(array_unique($ips)), 'base' => 'https://' . $host];
}
function grades_canvas_get(array $destination, string $token, int $page): array {
    $url = $destination['base'] . '/api/v1/courses?per_page=100&page=' . $page . '&include%5B%5D=total_scores';
    $body = '';
    $ch = curl_init($url);
    $resolve = [];
    foreach ($destination['ips'] as $ip) $resolve[] = $destination['host'] . ':443:' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_RESOLVE => $resolve,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json'],
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 3_000_000) return 0;
            $body .= $chunk; return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $error = curl_error($ch); curl_close($ch);
    if ($ok === false) throw new RuntimeException('Could not connect to Canvas: ' . ($error ?: 'request failed'));
    if ($status === 401) throw new RuntimeException('Canvas returned HTTP 401 Unauthorized. The token was not accepted for this school URL; re-enter the same token that succeeded in your command-line check.');
    if ($status === 403) throw new RuntimeException('Canvas returned HTTP 403 Forbidden. The token reached Canvas, but this request was denied; check the token permissions and Canvas account access.');
    if ($status < 200 || $status >= 300) throw new RuntimeException('Canvas returned HTTP ' . $status);
    $items = json_decode($body, true);
    if (!is_array($items) || (array_is_list($items) === false && $items !== [])) throw new RuntimeException('Canvas returned an unexpected course response');
    return $items;
}
function grades_normalize_scale(mixed $input): array {
    if (!is_array($input) || count($input) < 2 || count($input) > 20) grades_fail('Add between 2 and 20 grade-scale rows');
    $rows = []; $seen = [];
    foreach ($input as $row) {
        if (!is_array($row)) grades_fail('Invalid GPA scale row');
        $letter = strtoupper(trim((string)($row['letter'] ?? '')));
        $min = filter_var($row['min_percent'] ?? null, FILTER_VALIDATE_FLOAT);
        $points = filter_var($row['points'] ?? null, FILTER_VALIDATE_FLOAT);
        if (!preg_match('/^[A-F][+-]?$/', $letter) || isset($seen[$letter]) || $min === false || $min < 0 || $min > 100 || $points === false || $points < 0 || $points > 5) grades_fail('Check the grade letters, percentage cutoffs, and GPA points');
        $seen[$letter] = true; $rows[] = ['letter' => $letter, 'min_percent' => round((float)$min, 2), 'points' => round((float)$points, 3)];
    }
    if (!isset($seen['A']) || !isset($seen['F'])) grades_fail('The GPA scale must include A and F');
    usort($rows, static fn($a, $b) => $b['min_percent'] <=> $a['min_percent']);
    return $rows;
}
function grades_course_rows(PDO $pdo, int $uid): array {
    $q = $pdo->prepare("SELECT id, source, canvas_course_id, name, current_score, current_grade, manual_score, manual_grade, a_cutoff, credits, exclude_gpa, updated_at FROM grades_courses WHERE user_id = ? AND active = 1 ORDER BY source, name, id");
    $q->execute([$uid]);
    return array_map(static function ($r) {
        foreach (['id'] as $key) $r[$key] = (int)$r[$key];
        foreach (['current_score','manual_score','a_cutoff','credits'] as $key) $r[$key] = $r[$key] === null ? null : (float)$r[$key];
        $r['exclude_gpa'] = (bool)$r['exclude_gpa'];
        return $r;
    }, $q->fetchAll());
}
function grades_refresh(PDO $pdo, int $uid, array $setting): ?string {
    if (empty($setting['enabled']) || empty($setting['canvas_base_url']) || empty($setting['canvas_token_ciphertext'])) return null;
    $today = (new DateTimeImmutable('now', new DateTimeZone((string)(config()['timezone'] ?? 'UTC'))))->format('Y-m-d');
    if (($setting['last_attempt_date'] ?? null) === $today) return null;
    $claim = $pdo->prepare('UPDATE grades_settings SET last_attempt_date = ? WHERE user_id = ? AND (last_attempt_date IS NULL OR last_attempt_date < ?)');
    $claim->execute([$today, $uid, $today]);
    if ($claim->rowCount() !== 1) return null;
    try {
        $destination = grades_canvas_host((string)$setting['canvas_base_url']);
        $token = grades_decrypt_token((string)$setting['canvas_token_ciphertext']);
        $all = [];
        for ($page = 1; $page <= 5; $page++) {
            $rows = grades_canvas_get($destination, $token, $page);
            foreach ($rows as $row) if (is_array($row) && isset($row['id']) && !in_array((string)($row['workflow_state'] ?? ''), ['deleted'], true)) $all[] = $row;
            if (count($rows) < 100) break;
        }
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE grades_courses SET active = 0 WHERE user_id = ? AND source = 'canvas'")->execute([$uid]);
        $scale = grades_scale($setting['gpa_scale'] ?? null); $defaultA = 90.0;
        foreach ($scale as $band) if (($band['letter'] ?? '') === 'A') $defaultA = (float)$band['min_percent'];
        $upsert = $pdo->prepare("INSERT INTO grades_courses (user_id, source, canvas_course_id, name, current_score, current_grade, a_cutoff, active)
            VALUES (?, 'canvas', ?, ?, ?, ?, ?, 1)
            ON DUPLICATE KEY UPDATE name = VALUES(name), current_score = VALUES(current_score), current_grade = VALUES(current_grade), active = 1");
        foreach ($all as $course) {
            $score = null; $grade = null;
            foreach (($course['enrollments'] ?? []) as $enrollment) {
                if (!is_array($enrollment)) continue;
                $scoreCandidate = $enrollment['computed_current_score'] ?? $enrollment['grades']['current_score'] ?? $enrollment['current_score'] ?? null;
                $gradeCandidate = $enrollment['computed_current_grade'] ?? $enrollment['grades']['current_grade'] ?? $enrollment['current_grade'] ?? null;
                if (is_numeric($scoreCandidate) && (float)$scoreCandidate >= 0 && (float)$scoreCandidate <= 100) $score = (float)$scoreCandidate;
                if (is_string($gradeCandidate) && trim($gradeCandidate) !== '') $grade = strtoupper(trim($gradeCandidate));
                if ($score !== null || $grade !== null) break;
            }
            if ($score === null && isset($course['total_scores']['current_score']) && is_numeric($course['total_scores']['current_score'])) $score = (float)$course['total_scores']['current_score'];
            if ($grade === null && is_string($course['total_scores']['current_grade'] ?? null)) $grade = strtoupper(trim($course['total_scores']['current_grade']));
            if ($score !== null && ($score < 0 || $score > 100)) $score = null;
            $name = trim((string)($course['name'] ?? 'Canvas course'));
            if ($name === '') $name = 'Canvas course';
            $upsert->execute([$uid, substr((string)$course['id'], 0, 40), mb_substr($name, 0, 160), $score, $grade, $defaultA]);
        }
        $pdo->prepare('UPDATE grades_settings SET last_synced_at = NOW() WHERE user_id = ?')->execute([$uid]);
        $pdo->commit();
        return null;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Grades Canvas refresh failed: ' . $e->getMessage());
        return $e->getMessage();
    }
}

try {
    $pdo = db(); $uid = auth_user_id();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (($_GET['view'] ?? '') !== 'grades') grades_fail('Unknown Grades view', 400);
        $settings = grades_settings($pdo, $uid);
        if (!$settings) json_out(['enabled' => false, 'courses' => [], 'gpa_scale' => GRADES_DEFAULT_SCALE, 'last_synced_at' => null]);
        $refreshError = grades_refresh($pdo, $uid, $settings);
        $settings = grades_settings($pdo, $uid);
        json_out([
            'enabled' => (bool)$settings['enabled'],
            'courses' => !empty($settings['enabled']) ? grades_course_rows($pdo, $uid) : [],
            'gpa_scale' => grades_scale($settings['gpa_scale'] ?? null),
            'last_synced_at' => $settings['last_synced_at'] ?? null,
            'token_configured' => !empty($settings['canvas_token_ciphertext']),
            'refresh_error' => $refreshError,
        ]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') grades_fail('Method not allowed', 405);
    require_same_origin();
    $input = read_json(); $action = (string)($input['action'] ?? '');
    if ($action === 'settings_save') {
        $enabled = filter_var($input['enabled'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null) grades_fail('Choose whether Grades is enabled');
        $url = trim((string)($input['canvas_url'] ?? ''));
        if ($url !== '') { $destination = grades_canvas_host($url); $url = $destination['base']; }
        $existing = grades_settings($pdo, $uid);
        $token = trim((string)($input['canvas_token'] ?? ''));
        $cipher = $existing['canvas_token_ciphertext'] ?? null;
        $clearToken = !empty($input['clear_token']);
        if ($token === '' && !empty($cipher) && !$clearToken
            && strtolower(rtrim((string)($existing['canvas_base_url'] ?? ''), '/')) !== strtolower(rtrim($url, '/'))) {
            grades_fail('Enter a new Canvas API key when changing the school URL, or remove the saved key first');
        }
        if ($token !== '') {
            if ($url === '') grades_fail('Add your Canvas school URL before saving an API key');
            // Canvas access tokens can be substantially longer than legacy PATs.
            // Bound the input to keep request sizes reasonable without rejecting valid tokens.
            if (strlen($token) > 8192) grades_fail('Canvas API key is too long (maximum 8192 characters)');
            try { $cipher = grades_encrypt_token($token); }
            catch (Throwable $e) { grades_fail($e->getMessage(), 503); }
        }
        if ($clearToken) $cipher = null;
        $oldUrl = strtolower(rtrim((string)($existing['canvas_base_url'] ?? ''), '/'));
        $newUrl = strtolower(rtrim($url, '/'));
        $connectionChanged = !$existing
            || (bool)($existing['enabled'] ?? false) !== $enabled
            || $oldUrl !== $newUrl
            || $token !== ''
            || $clearToken;
        $scale = grades_normalize_scale($input['gpa_scale'] ?? null);
        $pdo->prepare('INSERT INTO grades_settings (user_id, enabled, canvas_base_url, canvas_token_ciphertext, gpa_scale) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), canvas_base_url = VALUES(canvas_base_url), canvas_token_ciphertext = VALUES(canvas_token_ciphertext), gpa_scale = VALUES(gpa_scale)')
            ->execute([$uid, $enabled ? 1 : 0, $url !== '' ? $url : null, $cipher, json_encode($scale, JSON_THROW_ON_ERROR)]);
        // Allow an immediate retry when the user changes or re-enters Canvas credentials,
        // even if an earlier daily attempt failed.
        if ($connectionChanged) $pdo->prepare('UPDATE grades_settings SET last_attempt_date = NULL WHERE user_id = ?')->execute([$uid]);
        bump_version();
        json_out(['ok' => true, 'enabled' => $enabled, 'canvas_url' => $url, 'token_configured' => (bool)$cipher, 'gpa_scale' => $scale]);
    }
    if ($action === 'course_add') {
        $name = trim((string)($input['name'] ?? '')); $grade = strtoupper(trim((string)($input['grade'] ?? '')));
        if ($name === '' || mb_strlen($name) > 160) grades_fail('Enter a course name up to 160 characters');
        $score = null; $letter = null;
        if (is_numeric($grade)) { $score = (float)$grade; if ($score < 0 || $score > 100) grades_fail('Grade percentage must be from 0 to 100'); }
        elseif (preg_match('/^[A-F][+-]?$/', $grade)) $letter = $grade;
        else grades_fail('Enter a percentage from 0 to 100 or a letter grade such as B+');
        $credits = filter_var($input['credits'] ?? 3, FILTER_VALIDATE_FLOAT);
        if ($credits === false || $credits <= 0 || $credits > 30) grades_fail('Credits must be greater than 0 and at most 30');
        $settings = grades_settings($pdo, $uid); $scale = grades_scale($settings['gpa_scale'] ?? null);
        $a = 90.0; foreach ($scale as $r) if (($r['letter'] ?? '') === 'A') $a = (float)$r['min_percent'];
        $pdo->prepare("INSERT INTO grades_courses (user_id, source, name, manual_score, manual_grade, a_cutoff, credits) VALUES (?, 'manual', ?, ?, ?, ?, ?)")
            ->execute([$uid, $name, $score, $letter, $a, $credits]);
        bump_version();
        json_out(['ok' => true]);
    }
    if ($action === 'course_update') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $cutoff = filter_var($input['a_cutoff'] ?? null, FILTER_VALIDATE_FLOAT);
        $credits = filter_var($input['credits'] ?? null, FILTER_VALIDATE_FLOAT);
        $exclude = filter_var($input['exclude_gpa'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if (!$id || $cutoff === false || $cutoff < 0 || $cutoff > 100 || $credits === false || $credits <= 0 || $credits > 30 || $exclude === null) grades_fail('Check the A threshold, credit hours, and GPA setting');
        $q = $pdo->prepare('UPDATE grades_courses SET a_cutoff = ?, credits = ?, exclude_gpa = ? WHERE id = ? AND user_id = ? AND active = 1');
        $q->execute([$cutoff, $credits, $exclude ? 1 : 0, $id, $uid]);
        if (!$q->rowCount()) { $exists = $pdo->prepare('SELECT 1 FROM grades_courses WHERE id = ? AND user_id = ?'); $exists->execute([$id, $uid]); if (!$exists->fetchColumn()) grades_fail('Course not found', 404); }
        bump_version();
        json_out(['ok' => true]);
    }
    if ($action === 'course_delete') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) grades_fail('Invalid course');
        $q = $pdo->prepare("DELETE FROM grades_courses WHERE id = ? AND user_id = ? AND source = 'manual'"); $q->execute([$id, $uid]);
        if (!$q->rowCount()) grades_fail('Manual course not found', 404);
        bump_version();
        json_out(['ok' => true]);
    }
    grades_fail('Unknown Grades action', 400);
} catch (Throwable $e) {
    error_log('Grades API: ' . $e->getMessage());
    json_out(['error' => 'Grades request failed'], 500);
}
