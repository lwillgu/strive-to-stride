<?php
declare(strict_types=1);

// Sync read endpoint: returns rows changed since a sequence number.
// Requests: GET sync.php?since=<seq>. Response includes changed rows and tombstones.
// The client stores the returned "seq" and sends it next time.

require __DIR__ . '/../../src/bootstrap.php';

// Same tables and key columns as the sync_log triggers in migration 26.
const SYNC_TABLES = [
    'tasks' => ['id'],
    'expenses' => ['id'],
    'categories' => ['id'],
    'weeks' => ['week_start'],
    'points_plans' => ['week_start'],
    'goal_plans' => ['id'],
    'goal_plan_checks' => ['goal_id', 'check_date'],
    'user_goal_types' => ['goal_key'],
    'custom_modules' => ['id'],
    'custom_module_items' => ['id'],
    'custom_module_entries' => ['item_id', 'entry_date'],
    'point_rules' => ['id'],
    'modules' => ['id'],
    'point_groups' => ['id'],
    'module_tasks' => ['id'],
    'module_task_completions' => ['task_id', 'occurrence_date'],
    'module_task_dismissals' => ['task_id', 'occurrence_date'],
    'module_task_moves' => ['task_id', 'from_date'],
    'module_task_point_rules' => ['id'],
    'module_points_goals' => ['module_id', 'week_start'],
    'module_goal_categories' => ['id'],
    'module_goals' => ['id'],
    'module_goal_checks' => ['goal_id', 'check_date'],
    'module_budgets' => ['id'],
    'module_budget_periods' => ['budget_id', 'period_start'],
    'module_budget_categories' => ['id'],
    'module_expenses' => ['id'],
    'module_checkins' => ['id'],
    'module_checkin_entries' => ['checkin_id', 'entry_date'],
    'module_goal_weeks' => ['goal_id', 'week_start'],
];
const SYNC_PAGE = 300;

// Same sign-in check as api.php: a read-only session, released early so polling never blocks other requests.
require_auth(true);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
$uid = auth_user_id();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_out(['error' => 'method not allowed'], 405);
}

if (($_GET['since'] ?? '') === 'latest') {
    // Start-of-session cursor: the user's newest sequence, with no changes returned.
    $latest = db()->prepare('SELECT COALESCE(MAX(seq), 0) FROM sync_log WHERE user_id = ?');
    $latest->execute([$uid]);
    json_out(['ok' => true, 'seq' => (int)$latest->fetchColumn(), 'has_more' => false, 'changes' => []]);
}

$since = filter_var($_GET['since'] ?? 0, FILTER_VALIDATE_INT);
if ($since === false || $since < 0) json_out(['error' => 'since must be a sequence number'], 400);

$pdo = db();

// One row per changed record: its newest sequence number. Limit+1 tells us whether more remain.
$log = $pdo->prepare(
    'SELECT table_name, pk, MAX(seq) AS seq FROM sync_log
     WHERE user_id = ? AND seq > ?
     GROUP BY table_name, pk
     ORDER BY MAX(seq)
     LIMIT ' . (SYNC_PAGE + 1)
);
$log->execute([$uid, $since]);
$rows = $log->fetchAll();
$hasMore = count($rows) > SYNC_PAGE;
if ($hasMore) array_pop($rows);

$changes = [];
$cursor = $since;

// Group the changed keys by table, so each table is read with one query instead of one per row.
$byTable = [];
foreach ($rows as $entry) {
    $table = (string)$entry['table_name'];
    $cursor = max($cursor, (int)$entry['seq']);
    if (!isset(SYNC_TABLES[$table])) continue;

    $pk = json_decode((string)$entry['pk'], true);
    if (!is_array($pk)) continue;
    unset($pk['user_id']);

    $keyCols = SYNC_TABLES[$table];
    $keyVals = [];
    foreach ($keyCols as $col) {
        if (!array_key_exists($col, $pk)) continue 2;
        $keyVals[$col] = $pk[$col];
    }
    $byTable[$table][] = $keyVals;
}

foreach ($byTable as $table => $keys) {
    $keyCols = SYNC_TABLES[$table];
    $found = [];
    // Chunk the IN lookups so a large page never builds an oversized statement.
    foreach (array_chunk($keys, 100) as $chunk) {
        if (count($keyCols) === 1) {
            $col = $keyCols[0];
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $params = [$uid];
            foreach ($chunk as $k) $params[] = $k[$col];
            $q = $pdo->prepare("SELECT * FROM $table WHERE user_id = ? AND $col IN ($ph)");
            $q->execute($params);
            foreach ($q->fetchAll() as $row) $found[$row[$col]] = $row;
        } else {
            // Composite keys: match each tuple with OR groups.
            $parts = [];
            $params = [$uid];
            foreach ($chunk as $k) {
                $tuple = [];
                foreach ($keyCols as $col) { $tuple[] = "$col = ?"; $params[] = $k[$col]; }
                $parts[] = '(' . implode(' AND ', $tuple) . ')';
            }
            $q = $pdo->prepare("SELECT * FROM $table WHERE user_id = ? AND (" . implode(' OR ', $parts) . ')');
            $q->execute($params);
            foreach ($q->fetchAll() as $row) {
                $found[implode("\0", array_map(fn($c) => (string)$row[$c], $keyCols))] = $row;
            }
        }
    }

    foreach ($keys as $k) {
        if (count($keyCols) === 1) {
            $id = (string)$k[$keyCols[0]];
            $data = $found[$id] ?? null;
        } else {
            $id = implode("\0", array_map(fn($c) => (string)$k[$c], $keyCols));
            $data = $found[$id] ?? null;
        }
        if ($data === null) {
            $changes[] = ['table' => $table, 'key' => $k, 'deleted' => true];
        } else {
            unset($data['user_id']);
            $changes[] = ['table' => $table, 'key' => $k, 'deleted' => false, 'data' => $data];
        }
    }
}

json_out([
    'ok' => true,
    'seq' => $cursor,
    'has_more' => $hasMore,
    'changes' => $changes,
]);
