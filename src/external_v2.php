<?php
declare(strict_types=1);

// External API v2: export and import any data category.
// Loaded by external-api.php for requests that include an "op" field.
// Text in encrypted fields (description, notes, detail) is ciphertext from the client;
// the server never sees a passphrase or key.

final class ExtValidation extends RuntimeException {}

const EXT_RESOURCES = ['expenses', 'tasks', 'categories', 'weeks', 'goals', 'custom_entries', 'point_rules'];
const EXT_MAX_ITEMS = 500;

function ext_fail(string $message, int $code = 400, array $extra = []): never {
    json_out(['error' => $message] + $extra, $code);
}

function ext_send_json(string $json): never {
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $json;
    exit;
}

function ext_dispatch(PDO $pdo, array $account, array $body): never {
    $resource = (string)($body['resource'] ?? '');
    $op = (string)($body['op'] ?? '');
    if (!in_array($resource, EXT_RESOURCES, true)) {
        ext_fail('unknown resource', 400, ['resources' => EXT_RESOURCES]);
    }
    $scope = (string)($account['external_api_scope'] ?? 'full');
    $uid = (int)$account['id'];
    $st = $pdo->prepare('SELECT week_starts_on FROM users WHERE id = ?');
    $st->execute([$uid]);
    $ctx = [
        'pdo' => $pdo,
        'uid' => $uid,
        'encrypted' => (int)$account['text_encryption_state'] === 1,
        'week_starts_on' => (int)$st->fetchColumn(),
        'salt' => $account['text_encryption_salt'] ?? null,
    ];
    if ($op === 'export') {
        if (!in_array($scope, ['read', 'full'], true)) ext_fail('this key cannot read data', 403);
        ext_export($ctx, $resource, $body);
    }
    if ($op === 'import') {
        if (!in_array($scope, ['write', 'full'], true)) ext_fail('this key cannot write data', 403);
        ext_import($ctx, $resource, $body);
    }
    ext_fail('op must be "export" or "import"');
}

// ---------- Shared validation ----------

function ext_int(mixed $v, int $min, int $max, string $name): int {
    $n = filter_var($v, FILTER_VALIDATE_INT);
    if ($n === false || $n < $min || $n > $max) ext_fail("$name must be an integer from $min to $max");
    return $n;
}

// Optional from/to range (both or neither), as dates.
function ext_range(array $body): array {
    $from = $body['from'] ?? null;
    $to = $body['to'] ?? null;
    if (($from === null) !== ($to === null)) ext_fail('provide both from and to, or neither');
    if ($from === null) return [null, null];
    $from = need_date($from);
    $to = need_date($to);
    if ($from > $to) ext_fail('from must be on or before to');
    return [$from, $to];
}

function ext_money(int $cents): float {
    return round($cents / 100, 2);
}

function ext_week_start(string $date, int $startDow): string {
    $d = new DateTimeImmutable($date);
    $diff = ((int)$d->format('w') - $startDow + 7) % 7;
    return $d->modify("-$diff days")->format('Y-m-d');
}

// Runs a query with LIMIT limit+1 so the caller knows whether more rows exist.
function ext_page(PDO $pdo, string $sql, array $params, string $orderSql, int $limit, bool &$hasMore): array {
    $st = $pdo->prepare($sql . ' ORDER BY ' . $orderSql . ' LIMIT ' . ($limit + 1));
    $st->execute($params);
    $rows = $st->fetchAll();
    $hasMore = count($rows) > $limit;
    if ($hasMore) array_pop($rows);
    return $rows;
}

// Encrypted-field rule: an encrypted account accepts only ciphertext, and a plain
// account accepts only plain text. Empty values become null.
function ext_text(array $c, mixed $v, string $field, int $max): ?string {
    if ($v === null) return null;
    $s = trim((string)$v);
    if ($s === '') return null;
    $cipher = is_encrypted_text($s);
    if ($c['encrypted'] && !$cipher) {
        throw new ExtValidation("$field: this account uses text encryption, so encrypt this text in the client before sending");
    }
    if (!$c['encrypted'] && $cipher) {
        throw new ExtValidation("$field: this account does not use text encryption, so send plain text");
    }
    if (!$cipher && mb_strlen($s) > $max) throw new ExtValidation("$field: must be $max characters or fewer");
    return $s;
}

function ext_title(mixed $v, string $field): string {
    $s = trim((string)($v ?? ''));
    if ($s === '' || mb_strlen($s) > 255) throw new ExtValidation("$field: title must be 1-255 characters");
    return $s;
}

function ext_date(mixed $v, string $field): string {
    $s = (string)($v ?? '');
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) throw new ExtValidation("$field: use YYYY-MM-DD");
    return $s;
}

function ext_date_opt(mixed $v, string $field): ?string {
    return ($v === null || $v === '') ? null : ext_date($v, $field);
}

function ext_cents(mixed $v, string $field, bool $allowNegative = true, bool $allowNull = false): ?int {
    if ($v === null || $v === '') {
        if ($allowNull) return null;
        throw new ExtValidation("$field: amount is required");
    }
    $s = str_replace(['$', ','], '', trim((string)$v));
    $pattern = $allowNegative ? '/^-?\d{1,7}(\.\d{1,2})?$/' : '/^\d{1,7}(\.\d{1,2})?$/';
    if (!preg_match($pattern, $s)) throw new ExtValidation("$field: bad amount");
    $negative = str_starts_with($s, '-');
    [$dollars, $fraction] = array_pad(explode('.', $negative ? substr($s, 1) : $s, 2), 2, '');
    $total = ((int)$dollars * 100) + (int)str_pad($fraction, 2, '0');
    return $negative ? -$total : $total;
}

function ext_points(mixed $v, string $field, int $max = 100): ?int {
    if ($v === null || $v === '') return null;
    if (!is_numeric($v) || (int)$v != $v || $v < 0 || $v > $max) {
        throw new ExtValidation("$field: points must be 0-$max");
    }
    return (int)$v;
}

function ext_category_id(PDO $pdo, int $uid, string $name): ?int {
    $name = trim($name);
    if ($name === '') return null;
    if (mb_strlen($name) > 50) throw new ExtValidation('category name must be 50 characters or fewer');
    $st = $pdo->prepare('SELECT id FROM categories WHERE user_id = ? AND name = ?');
    $st->execute([$uid, $name]);
    $id = $st->fetchColumn();
    if ($id) return (int)$id;
    $pdo->prepare('INSERT INTO categories (user_id, name) VALUES (?, ?)')->execute([$uid, $name]);
    return (int)$pdo->lastInsertId();
}

function ext_entry_cursor(mixed $cursor): array {
    if ($cursor === null || $cursor === '') return ['1000-01-01', 0];
    $parts = explode('|', (string)$cursor, 2);
    if (count($parts) !== 2) ext_fail('cursor must look like YYYY-MM-DD|item_id');
    return [need_date($parts[0]), ext_int($parts[1], 0, PHP_INT_MAX, 'cursor')];
}

// ---------- Export ----------

function ext_export(array $c, string $resource, array $body): never {
    $pdo = $c['pdo'];
    $uid = $c['uid'];
    $limit = ext_int($body['limit'] ?? 500, 1, 1000, 'limit');
    [$from, $to] = ext_range($body);
    $cursor = $body['cursor'] ?? null;
    $hasMore = false;
    $items = [];
    $next = null;

    switch ($resource) {
        case 'expenses': {
            $afterId = ext_int($cursor ?? 0, 0, PHP_INT_MAX, 'cursor');
            // Maintain a numeric cursor for existing clients while combining
            // legacy expenses with native multi-budget module expenses.
            // Migrated module rows are omitted because their legacy originals
            // are still present in expenses.
            $moduleCursorOffset = 1000000000000;
            $legacyRows = [];
            $legacyHasMore = false;
            if ($afterId < $moduleCursorOffset) {
                $sql = "SELECT e.id, e.expense_date, e.amount_cents, e.description, COALESCE(c.name, '') AS category
                        FROM expenses e LEFT JOIN categories c ON c.id = e.category_id AND c.user_id = e.user_id
                        WHERE e.user_id = ? AND e.id > ?";
                $p = [$uid, $afterId];
                if ($from !== null) { $sql .= ' AND e.expense_date BETWEEN ? AND ?'; array_push($p, $from, $to); }
                $st = $pdo->prepare($sql . ' ORDER BY e.id ASC LIMIT ' . ($limit + 1));
                $st->execute($p);
                $legacyRows = $st->fetchAll();
                $legacyHasMore = count($legacyRows) > $limit;
                if ($legacyHasMore) array_pop($legacyRows);
            }

            foreach ($legacyRows as $r) {
                $id = (int)$r['id'];
                $items[] = ['_cursor' => $id, 'id' => $id, 'date' => $r['expense_date'],
                    'amount' => ext_money((int)$r['amount_cents']), 'amount_cents' => (int)$r['amount_cents'],
                    'description' => (string)$r['description'], 'category' => (string)$r['category']];
            }

            $moduleHasMore = false;
            if (!$legacyHasMore) {
                $moduleAfterId = $afterId >= $moduleCursorOffset ? $afterId - $moduleCursorOffset : 0;
                $remaining = max(0, $limit - count($items));
                $sql = "SELECT e.id, e.expense_date, e.amount_cents, e.description, COALESCE(c.name, '') AS category
                        FROM module_expenses e
                        LEFT JOIN module_budget_categories c
                          ON c.id = e.category_id AND c.budget_id = e.budget_id AND c.user_id = e.user_id
                        WHERE e.user_id = ? AND e.id > ? AND e.legacy_id IS NULL";
                $p = [$uid, $moduleAfterId];
                if ($from !== null) { $sql .= ' AND e.expense_date BETWEEN ? AND ?'; array_push($p, $from, $to); }
                $st = $pdo->prepare($sql . ' ORDER BY e.id ASC LIMIT ' . ($remaining + 1));
                $st->execute($p);
                $moduleRows = $st->fetchAll();
                $moduleHasMore = count($moduleRows) > $remaining;
                if ($moduleHasMore) array_pop($moduleRows);
                foreach ($moduleRows as $r) {
                    $id = (int)$r['id'];
                    $items[] = ['_cursor' => $moduleCursorOffset + $id, 'id' => 'm-' . $id,
                        'date' => $r['expense_date'], 'amount' => ext_money((int)$r['amount_cents']),
                        'amount_cents' => (int)$r['amount_cents'], 'description' => (string)$r['description'],
                        'category' => (string)$r['category']];
                }
            }
            $hasMore = $legacyHasMore || $moduleHasMore;
            $next = $items ? (int)$items[count($items) - 1]['_cursor'] : null;
            foreach ($items as &$item) unset($item['_cursor']);
            unset($item);
            break;
        }
        case 'tasks': {
            $afterId = ext_int($cursor ?? 0, 0, PHP_INT_MAX, 'cursor');
            $sql = 'SELECT id, title, notes, task_date, points, points_source, done, completed_on
                    FROM tasks WHERE user_id = ? AND id > ?';
            $p = [$uid, $afterId];
            if ($from !== null) { $sql .= ' AND task_date BETWEEN ? AND ?'; array_push($p, $from, $to); }
            foreach (ext_page($pdo, $sql, $p, 'id', $limit, $hasMore) as $r) {
                $items[] = ['id' => (int)$r['id'], 'title' => (string)$r['title'], 'notes' => $r['notes'],
                    'date' => $r['task_date'], 'points' => $r['points'] === null ? null : (int)$r['points'],
                    'points_source' => $r['points_source'], 'done' => (bool)$r['done'],
                    'completed_on' => $r['completed_on']];
            }
            $next = $items ? end($items)['id'] : null;
            break;
        }
        case 'categories': {
            $afterId = ext_int($cursor ?? 0, 0, PHP_INT_MAX, 'cursor');
            foreach (ext_page($pdo, 'SELECT id, name, sort_order FROM categories WHERE user_id = ? AND id > ?',
                [$uid, $afterId], 'id', $limit, $hasMore) as $r) {
                $items[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'sort_order' => (int)$r['sort_order']];
            }
            $next = $items ? end($items)['id'] : null;
            break;
        }
        case 'weeks': {
            $afterWeek = is_string($cursor) && $cursor !== '' ? need_date($cursor) : '1000-01-01';
            $sql = 'SELECT ws.week_start, w.budget_cents, p.points_goal FROM (
                        SELECT week_start FROM weeks WHERE user_id = ?
                        UNION SELECT week_start FROM points_plans WHERE user_id = ?
                    ) ws
                    LEFT JOIN weeks w ON w.user_id = ? AND w.week_start = ws.week_start
                    LEFT JOIN points_plans p ON p.user_id = ? AND p.week_start = ws.week_start
                    WHERE ws.week_start > ?';
            $p = [$uid, $uid, $uid, $uid, $afterWeek];
            if ($from !== null) { $sql .= ' AND ws.week_start BETWEEN ? AND ?'; array_push($p, $from, $to); }
            foreach (ext_page($pdo, $sql, $p, 'ws.week_start', $limit, $hasMore) as $r) {
                $items[] = ['week_start' => $r['week_start'],
                    'budget' => $r['budget_cents'] === null ? null : ext_money((int)$r['budget_cents']),
                    'budget_cents' => $r['budget_cents'] === null ? null : (int)$r['budget_cents'],
                    'points_goal' => $r['points_goal'] === null ? null : (int)$r['points_goal']];
            }
            $next = $items ? end($items)['week_start'] : null;
            break;
        }
        case 'goals': {
            $afterId = ext_int($cursor ?? 0, 0, PHP_INT_MAX, 'cursor');
            $sql = 'SELECT p.id, p.week_start, p.category_key, p.title, p.target_count, p.active, t.label AS category
                    FROM goal_plans p
                    LEFT JOIN user_goal_types t ON t.user_id = p.user_id AND t.goal_key = p.category_key
                    WHERE p.user_id = ? AND p.id > ?';
            $p = [$uid, $afterId];
            if ($from !== null) { $sql .= ' AND p.week_start BETWEEN ? AND ?'; array_push($p, $from, $to); }
            $rows = ext_page($pdo, $sql, $p, 'p.id', $limit, $hasMore);
            $checks = [];
            if ($rows) {
                $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $cs = $pdo->prepare("SELECT goal_id, check_date FROM goal_plan_checks WHERE user_id = ? AND goal_id IN ($marks) ORDER BY check_date");
                $cs->execute(array_merge([$uid], $ids));
                foreach ($cs->fetchAll() as $row) $checks[(int)$row['goal_id']][] = $row['check_date'];
            }
            foreach ($rows as $r) {
                $id = (int)$r['id'];
                $items[] = ['id' => $id, 'week_start' => $r['week_start'], 'category' => (string)($r['category'] ?? $r['category_key']),
                    'title' => (string)$r['title'], 'target_count' => (int)$r['target_count'],
                    'active' => (bool)$r['active'], 'completed_dates' => $checks[$id] ?? []];
            }
            $next = $items ? end($items)['id'] : null;
            break;
        }
        case 'custom_entries': {
            [$curDate, $curItem] = ext_entry_cursor($cursor);
            $sql = 'SELECT e.entry_date, e.item_id, e.points, e.detail, i.label, m.name AS module
                    FROM custom_module_entries e
                    JOIN custom_module_items i ON i.user_id = e.user_id AND i.id = e.item_id
                    JOIN custom_modules m ON m.user_id = i.user_id AND m.id = i.module_id
                    WHERE e.user_id = ? AND (e.entry_date > ? OR (e.entry_date = ? AND e.item_id > ?))';
            $p = [$uid, $curDate, $curDate, $curItem];
            if ($from !== null) { $sql .= ' AND e.entry_date BETWEEN ? AND ?'; array_push($p, $from, $to); }
            $rows = ext_page($pdo, $sql, $p, 'e.entry_date, e.item_id', $limit, $hasMore);
            foreach ($rows as $r) {
                $items[] = ['module' => (string)$r['module'], 'item' => (string)$r['label'], 'date' => $r['entry_date'],
                    'points' => (int)$r['points'], 'detail' => $r['detail'] === null ? null : (string)$r['detail']];
            }
            if ($rows) {
                $last = end($rows);
                $next = $last['entry_date'] . '|' . (int)$last['item_id'];
            }
            break;
        }
        case 'point_rules': {
            $afterId = ext_int($cursor ?? 0, 0, PHP_INT_MAX, 'cursor');
            foreach (ext_page($pdo, 'SELECT id, pattern, points FROM point_rules WHERE user_id = ? AND id > ?',
                [$uid, $afterId], 'id', $limit, $hasMore) as $r) {
                $items[] = ['id' => (int)$r['id'], 'pattern' => (string)$r['pattern'], 'points' => (int)$r['points']];
            }
            $next = $items ? end($items)['id'] : null;
            break;
        }
    }

    ext_send_json(json_encode([
        'ok' => true,
        'version' => 2,
        'resource' => $resource,
        'items' => $items,
        'has_more' => $hasMore,
        'next_cursor' => $next,
        'text_encryption' => [
            'enabled' => $c['encrypted'],
            'algorithm' => 'PBKDF2-SHA-256 + AES-256-GCM',
            'iterations' => 600000,
            'salt' => $c['salt'],
            'format' => 'sts1.<base64url iv>.<base64url ciphertext-and-tag>',
        ],
    ], JSON_UNESCAPED_SLASHES));
}

// ---------- Import ----------

function ext_import(array $c, string $resource, array $body): never {
    $pdo = $c['pdo'];
    $uid = $c['uid'];
    $items = $body['items'] ?? null;
    if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > EXT_MAX_ITEMS) {
        ext_fail('items must be a list of 1 to ' . EXT_MAX_ITEMS . ' objects');
    }
    foreach ($items as $it) {
        if (!is_array($it)) ext_fail('every entry in items must be an object');
    }

    // Imports must be idempotent so that a retried voice or shortcut request never duplicates data.
    $key = strtolower(trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '')));
    if (!preg_match('/^[a-f0-9-]{36}$/', $key)) {
        ext_fail('imports require an Idempotency-Key header containing a UUID', 400);
    }
    $busy = 'a request with this Idempotency-Key is still in progress; retry shortly';
    $st = $pdo->prepare('SELECT response_json FROM client_mutations WHERE user_id = ? AND mutation_id = ?');
    $st->execute([$uid, $key]);
    $saved = $st->fetch();
    if ($saved !== false) {
        if (is_string($saved['response_json']) && $saved['response_json'] !== '') ext_send_json($saved['response_json']);
        ext_fail($busy, 409);
    }
    try {
        $pdo->prepare('INSERT INTO client_mutations (user_id, mutation_id) VALUES (?, ?)')->execute([$uid, $key]);
    } catch (PDOException $e) {
        ext_fail($busy, 409);
    }

    $release = static function () use ($pdo, $uid, $key): void {
        $pdo->prepare('DELETE FROM client_mutations WHERE user_id = ? AND mutation_id = ? AND response_json IS NULL')
            ->execute([$uid, $key]);
    };

    $pdo->beginTransaction();
    try {
        $result = match ($resource) {
            'expenses' => ext_import_expenses($c, $items),
            'tasks' => ext_import_tasks($c, $items),
            'categories' => ext_import_categories($c, $items),
            'weeks' => ext_import_weeks($c, $items),
            'goals' => ext_import_goals($c, $items),
            'custom_entries' => ext_import_custom_entries($c, $items),
            'point_rules' => ext_import_point_rules($c, $items),
        };
        $pdo->prepare('UPDATE users SET data_version = data_version + 1 WHERE id = ?')->execute([$uid]);
        $pdo->commit();
    } catch (ExtValidation $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $release();
        ext_fail($e->getMessage(), 422);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $release();
        error_log('External import failed: ' . $e->getMessage());
        ext_fail('server error', 500);
    }

    $json = json_encode(['ok' => true, 'version' => 2, 'resource' => $resource] + $result, JSON_UNESCAPED_SLASHES);
    $pdo->prepare('UPDATE client_mutations SET response_json = ? WHERE user_id = ? AND mutation_id = ?')
        ->execute([$json, $uid, $key]);
    ext_send_json($json);
}

function ext_import_expenses(array $c, array $items): array {
    $pdo = $c['pdo'];
    $ids = [];
    foreach ($items as $i => $it) {
        $f = "items[$i]";
        $date = ext_date($it['date'] ?? null, "$f.date");
        $cents = isset($it['amount_cents'])
            ? (filter_var($it['amount_cents'], FILTER_VALIDATE_INT) === false ? throw new ExtValidation("$f.amount_cents: must be an integer") : (int)$it['amount_cents'])
            : ext_cents($it['amount'] ?? null, "$f.amount");
        if ($cents === 0) throw new ExtValidation("$f.amount: cannot be zero");
        $desc = ext_text($c, $it['description'] ?? null, "$f.description", 255) ?? '';
        $categoryId = ext_category_id($pdo, $c['uid'], (string)($it['category'] ?? ''));
        $pdo->prepare('INSERT INTO expenses (user_id, expense_date, amount_cents, description, category_id) VALUES (?,?,?,?,?)')
            ->execute([$c['uid'], $date, $cents, $desc, $categoryId]);
        $ids[] = (int)$pdo->lastInsertId();
    }
    return ['count' => count($ids), 'ids' => $ids];
}

function ext_import_tasks(array $c, array $items): array {
    $pdo = $c['pdo'];
    $uid = $c['uid'];
    $rules = ext_rules($pdo, $uid);
    $nextOrder = [];
    $ids = [];
    foreach ($items as $i => $it) {
        $f = "items[$i]";
        $title = ext_title($it['title'] ?? null, "$f.title");
        $date = ext_date($it['date'] ?? null, "$f.date");
        $notes = ext_text($c, $it['notes'] ?? null, "$f.notes", 5000);
        $manual = ext_points($it['points'] ?? null, "$f.points");
        if ($manual !== null) {
            [$pts, $src] = [$manual, 'manual'];
        } else {
            $rule = match_points($title, $rules);
            [$pts, $src] = [$rule, $rule !== null ? 'rule' : null];
        }
        $done = filter_var($it['done'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $completedOn = $done ? (ext_date_opt($it['completed_on'] ?? null, "$f.completed_on") ?? $date) : null;
        if (!isset($nextOrder[$date])) {
            $st = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM tasks WHERE user_id = ? AND task_date = ?');
            $st->execute([$uid, $date]);
            $nextOrder[$date] = (int)$st->fetchColumn();
        }
        $order = ++$nextOrder[$date];
        $pdo->prepare('INSERT INTO tasks (user_id, title, notes, task_date, points, points_source, sort_order, done, completed_on)
                       VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$uid, $title, $notes, $date, $pts, $src, $order, $done ? 1 : 0, $completedOn]);
        $ids[] = (int)$pdo->lastInsertId();
    }
    return ['count' => count($ids), 'ids' => $ids];
}

function ext_rules(PDO $pdo, int $uid): array {
    $st = $pdo->prepare('SELECT pattern, points FROM point_rules WHERE user_id = ?');
    $st->execute([$uid]);
    return $st->fetchAll();
}

function ext_import_categories(array $c, array $items): array {
    $ids = [];
    foreach ($items as $i => $it) {
        $id = ext_category_id($c['pdo'], $c['uid'], (string)($it['name'] ?? ''));
        if ($id === null) throw new ExtValidation("items[$i].name: required");
        $ids[] = $id;
    }
    return ['count' => count($ids), 'ids' => $ids];
}

// Any date within a week identifies that week. Budget and points goal are set only when present.
function ext_import_weeks(array $c, array $items): array {
    $pdo = $c['pdo'];
    $uid = $c['uid'];
    $weeks = [];
    foreach ($items as $i => $it) {
        $f = "items[$i]";
        $ws = ext_week_start(ext_date($it['date'] ?? null, "$f.date"), $c['week_starts_on']);
        if (array_key_exists('budget', $it)) {
            $cents = ext_cents($it['budget'], "$f.budget", false, true);
            $pdo->prepare('INSERT INTO weeks (user_id, week_start, budget_cents) VALUES (?,?,?)
                           ON DUPLICATE KEY UPDATE budget_cents = VALUES(budget_cents)')
                ->execute([$uid, $ws, $cents]);
        }
        if (array_key_exists('points_goal', $it)) {
            $points = ext_points($it['points_goal'], "$f.points_goal", 1000);
            $pdo->prepare('INSERT INTO points_plans (user_id, week_start, points_goal) VALUES (?,?,?)
                           ON DUPLICATE KEY UPDATE points_goal = VALUES(points_goal)')
                ->execute([$uid, $ws, $points]);
        }
        $weeks[$ws] = true;
    }
    return ['count' => count($weeks), 'weeks' => array_keys($weeks)];
}

// Goal category can be given as its key or its label, case-insensitively.
function ext_import_goals(array $c, array $items): array {
    $pdo = $c['pdo'];
    $uid = $c['uid'];
    $st = $pdo->prepare('SELECT goal_key, label FROM user_goal_types WHERE user_id = ? AND active = 1');
    $st->execute([$uid]);
    $types = $st->fetchAll();
    $ids = [];
    foreach ($items as $i => $it) {
        $f = "items[$i]";
        $date = ext_date($it['date'] ?? null, "$f.date");
        $ws = ext_week_start($date, $c['week_starts_on']);
        $we = week_end($ws);
        $wanted = mb_strtolower(trim((string)($it['category'] ?? '')));
        $key = null;
        foreach ($types as $t) {
            if (mb_strtolower((string)$t['goal_key']) === $wanted || mb_strtolower((string)$t['label']) === $wanted) {
                $key = (string)$t['goal_key'];
                break;
            }
        }
        if ($key === null) throw new ExtValidation("$f.category: unknown goal category");
        $title = ext_title($it['title'] ?? null, "$f.title");
        $target = ext_int($it['target_count'] ?? 1, 1, 7, "$f.target_count");
        $pdo->prepare('INSERT INTO goal_plans (user_id, week_start, category_key, title, repeats_daily, target_count)
                       VALUES (?,?,?,?,?,?)')
            ->execute([$uid, $ws, $key, $title, $target === 7 ? 1 : 0, $target]);
        $goalId = (int)$pdo->lastInsertId();
        foreach ((array)($it['completed_dates'] ?? []) as $j => $done) {
            $d = ext_date($done, "$f.completed_dates[$j]");
            if ($d < $ws || $d > $we) throw new ExtValidation("$f.completed_dates[$j]: outside that goal's week");
            $pdo->prepare('INSERT IGNORE INTO goal_plan_checks (user_id, goal_id, check_date) VALUES (?,?,?)')
                ->execute([$uid, $goalId, $d]);
        }
        $ids[] = $goalId;
    }
    return ['count' => count($ids), 'ids' => $ids];
}

// Creates a missing module or item by name, then sets the day's entry (updating it if it exists).
function ext_import_custom_entries(array $c, array $items): array {
    $pdo = $c['pdo'];
    $uid = $c['uid'];
    $count = 0;
    foreach ($items as $i => $it) {
        $f = "items[$i]";
        $moduleName = trim((string)($it['module'] ?? ''));
        if ($moduleName === '' || mb_strlen($moduleName) > 80) throw new ExtValidation("$f.module: name must be 1-80 characters");
        $label = ext_title($it['item'] ?? null, "$f.item");
        $date = ext_date($it['date'] ?? null, "$f.date");
        $points = ext_points($it['points'] ?? null, "$f.points") ?? 0;
        $detail = ext_text($c, $it['detail'] ?? null, "$f.detail", 2000);

        $st = $pdo->prepare('SELECT id, module_type FROM custom_modules WHERE user_id = ? AND name = ? AND active = 1');
        $st->execute([$uid, $moduleName]);
        $module = $st->fetch();
        if ($module === false) {
            $pdo->prepare('INSERT INTO custom_modules (user_id, name) VALUES (?, ?)')->execute([$uid, $moduleName]);
            $moduleId = (int)$pdo->lastInsertId();
        } else {
            if ($module['module_type'] !== 'daily_check') {
                throw new ExtValidation("$f.module: '$moduleName' is a list module; add its items in the app");
            }
            $moduleId = (int)$module['id'];
        }

        $st = $pdo->prepare('SELECT id FROM custom_module_items WHERE user_id = ? AND module_id = ? AND label = ? AND active = 1');
        $st->execute([$uid, $moduleId, $label]);
        $itemId = $st->fetchColumn();
        if ($itemId === false) {
            $pdo->prepare('INSERT INTO custom_module_items (user_id, module_id, label, points) VALUES (?,?,?,?)')
                ->execute([$uid, $moduleId, $label, $points]);
            $itemId = (int)$pdo->lastInsertId();
        }

        $pdo->prepare('INSERT INTO custom_module_entries (user_id, item_id, entry_date, points, detail) VALUES (?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE points = VALUES(points), detail = VALUES(detail)')
            ->execute([$uid, (int)$itemId, $date, $points, $detail]);
        $count++;
    }
    return ['count' => $count];
}

// Rules match case-insensitively; an existing rule with the same pattern is updated.
function ext_import_point_rules(array $c, array $items): array {
    $pdo = $c['pdo'];
    $uid = $c['uid'];
    $ids = [];
    foreach ($items as $i => $it) {
        $f = "items[$i]";
        $pattern = trim((string)($it['pattern'] ?? ''));
        if ($pattern === '' || mb_strlen($pattern) > 100) throw new ExtValidation("$f.pattern: must be 1-100 characters");
        $points = ext_points($it['points'] ?? null, "$f.points");
        if ($points === null) throw new ExtValidation("$f.points: required");
        $st = $pdo->prepare('SELECT id FROM point_rules WHERE user_id = ? AND LOWER(pattern) = LOWER(?)');
        $st->execute([$uid, $pattern]);
        $existing = $st->fetchColumn();
        if ($existing) {
            $pdo->prepare('UPDATE point_rules SET points = ? WHERE id = ?')->execute([$points, (int)$existing]);
            $ids[] = (int)$existing;
        } else {
            $pdo->prepare('INSERT INTO point_rules (user_id, pattern, points) VALUES (?,?,?)')->execute([$uid, $pattern, $points]);
            $ids[] = (int)$pdo->lastInsertId();
        }
    }
    return ['count' => count($ids), 'ids' => $ids];
}
