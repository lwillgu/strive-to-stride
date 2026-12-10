<?php
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';
require __DIR__ . '/../../src/helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    json_out(['error' => 'method not allowed'], 405);
}
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    json_out(['error' => 'content type must be application/json'], 415);
}

function enforce_external_ip_limit(PDO $pdo): void {
    $key = hash('sha256', "external-api-ip\0" . trusted_client_ip());
    $blocked = false;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT IGNORE INTO auth_throttle (throttle_key, failures, window_started, locked_until) VALUES (?,0,NOW(),NULL)')->execute([$key]);
        $q = $pdo->prepare('SELECT failures, window_started < DATE_SUB(NOW(), INTERVAL 1 MINUTE) AS expired,
                                   locked_until > NOW() AS locked FROM auth_throttle WHERE throttle_key = ? FOR UPDATE');
        $q->execute([$key]);
        $row = $q->fetch();
        if (!$row) throw new RuntimeException('Could not read API throttle state');
        if ((int)$row['locked'] === 1) {
            $blocked = true;
        } elseif ((int)$row['expired'] === 1) {
            $pdo->prepare('UPDATE auth_throttle SET failures = 1, window_started = NOW(), locked_until = NULL WHERE throttle_key = ?')->execute([$key]);
        } elseif ((int)$row['failures'] >= 60) {
            $pdo->prepare('UPDATE auth_throttle SET locked_until = DATE_ADD(NOW(), INTERVAL 1 MINUTE) WHERE throttle_key = ?')->execute([$key]);
            $blocked = true;
        } else {
            $pdo->prepare('UPDATE auth_throttle SET failures = failures + 1 WHERE throttle_key = ?')->execute([$key]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if ($blocked) json_out(['error' => 'rate limit exceeded; retry in about one minute'], 429);
}

try {
    $authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($authorization !== '' && preg_match('/^Bearer\s+(.+)$/i', trim($authorization), $matches)) {
        $apiKey = trim($matches[1]);
    } else {
        $apiKey = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
    }
    if (!preg_match('/^strivetostride_[A-Za-z0-9_-]{43}$/', $apiKey)) {
        json_out(['error' => 'unauthorized'], 401);
    }
    $pdo = db();
    enforce_external_ip_limit($pdo);
    $presentedHash = hash('sha256', $apiKey);
    $keyQuery = $pdo->prepare('SELECT id, external_api_key_hash, text_encryption_state, text_encryption_salt, external_api_scope FROM users WHERE external_api_enabled = 1 AND external_api_key_hash = ? LIMIT 1');
    $keyQuery->execute([$presentedHash]);
    $account = $keyQuery->fetch();
    if (!$account || !hash_equals((string)$account['external_api_key_hash'], $presentedHash)) {
        json_out(['error' => 'unauthorized'], 401);
    }
    $rate = $pdo->prepare('UPDATE users SET external_api_last_request_at = NOW(6) WHERE id = ? AND (external_api_last_request_at IS NULL OR external_api_last_request_at < DATE_SUB(NOW(6), INTERVAL 250000 MICROSECOND))');
    $rate->execute([(int)$account['id']]);
    if ($rate->rowCount() !== 1) json_out(['error' => 'rate limit exceeded; pause briefly and retry'], 429);
    if (in_array((int)$account['text_encryption_state'], [2, 3], true)) {
        json_out(['error' => 'text encryption migration is in progress; retry later'], 423);
    }
    $uid = (int)$account['id'];

    $body = read_json();
    if (isset($body['op'])) {
        // v2: any category, export or import. See external_v2.php.
        require __DIR__ . '/../../src/external_v2.php';
        ext_dispatch($pdo, $account, $body);
    }
    // Legacy spending export (version 1) below.
    if (!in_array((string)($account['external_api_scope'] ?? 'full'), ['read', 'full'], true)) json_out(['error' => 'this key cannot read data'], 403);
    if (($body['version'] ?? 1) !== 1) json_out(['error' => 'unsupported API version'], 400);
    if (($body['type'] ?? '') !== 'spending_export') json_out(['error' => 'unsupported data type'], 400);

    $dateFrom = $body['date_from'] ?? null;
    $dateTo = $body['date_to'] ?? null;
    if (($dateFrom === null) !== ($dateTo === null)) {
        json_out(['error' => 'provide both date_from and date_to, or neither'], 400);
    }
    if ($dateFrom !== null) {
        if (!is_string($dateFrom) || !is_string($dateTo)) json_out(['error' => 'dates must be YYYY-MM-DD'], 400);
        $dateFrom = need_date($dateFrom);
        $dateTo = need_date($dateTo);
        if ($dateFrom > $dateTo) json_out(['error' => 'date_from must be on or before date_to'], 400);
    }

    $limit = filter_var($body['limit'] ?? 500, FILTER_VALIDATE_INT);
    $afterId = filter_var($body['after_id'] ?? 0, FILTER_VALIDATE_INT);
    if ($limit === false || $limit < 1 || $limit > 1000) json_out(['error' => 'limit must be 1 to 1000'], 400);
    if ($afterId === false || $afterId < 0) json_out(['error' => 'after_id must be zero or greater'], 400);

    $sql = 'SELECT e.id, e.expense_date, e.amount_cents, e.description, COALESCE(c.name, \'\') AS category
            FROM expenses e
            LEFT JOIN categories c ON c.id = e.category_id AND c.user_id = e.user_id
            WHERE e.user_id = ? AND e.id > ?';
    $params = [$uid, $afterId];
    if ($dateFrom !== null) {
        $sql .= ' AND e.expense_date BETWEEN ? AND ?';
        $params[] = $dateFrom;
        $params[] = $dateTo;
    }
    $sql .= ' ORDER BY e.id ASC LIMIT ' . ($limit + 1);
    $query = $pdo->prepare($sql);
    $query->execute($params);
    $rows = $query->fetchAll();
    $hasMore = count($rows) > $limit;
    if ($hasMore) array_pop($rows);

    $entries = [];
    foreach ($rows as $row) {
        $cents = (int)$row['amount_cents'];
        $entries[] = [
            'expense_id' => (int)$row['id'],
            'date' => (string)$row['expense_date'],
            'amount' => round($cents / 100, 2),
            'amount_cents' => $cents,
            'description' => (string)$row['description'],
            'description_encrypted' => (int)$account['text_encryption_state'] === 1,
            'category' => (string)$row['category'],
        ];
    }
    $nextAfterId = $rows ? (int)$rows[count($rows) - 1]['id'] : $afterId;
    json_out([
        'ok' => true,
        'version' => 1,
        'type' => 'spending_export',
        'entries' => $entries,
        'text_encryption' => [
            'enabled' => (int)$account['text_encryption_state'] === 1,
            'algorithm' => 'PBKDF2-SHA-256 + AES-256-GCM',
            'iterations' => 600000,
            'salt' => $account['text_encryption_salt'],
            'format' => 'sts1.<base64url iv>.<base64url ciphertext-and-tag>',
        ],
        'next_after_id' => $nextAfterId,
        'has_more' => $hasMore,
    ]);
} catch (Throwable $e) {
    error_log($e->getMessage());
    json_out(['error' => 'server error'], 500);
}
