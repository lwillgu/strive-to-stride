<?php
declare(strict_types=1);

// Write endpoint for the module tables (migration 27). Same sign-in, same-origin, and
// idempotency rules as api.php. Every write is recorded in sync_log by the triggers.
//
// POST modules-api.php  { "action": "...", "_mutation_id": "<uuid, optional>", ... }
// Returns { ok: true, ...result } or { error } with 400, 403, 404, 409, or 422.
//
// Weekdays use 0 = Sunday ... 6 = Saturday (the same as JavaScript's getDay()).

require __DIR__ . '/../../src/bootstrap.php';
require __DIR__ . '/../../src/helpers.php';

require_auth(true);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_out(['error' => 'method not allowed'], 405);
require_same_origin();

final class ModErr extends RuntimeException {
    public function __construct(string $message, public int $status = 422) { parent::__construct($message); }
}

// ---------- validation helpers ----------

function mod_int(mixed $v, string $f, int $min, int $max, bool $required = true): ?int {
    if ($v === null || $v === '') {
        if ($required) throw new ModErr("$f is required");
        return null;
    }
    $n = filter_var($v, FILTER_VALIDATE_INT);
    if ($n === false || $n < $min || $n > $max) throw new ModErr("$f must be a whole number from $min to $max");
    return $n;
}

function mod_date(mixed $v, string $f, bool $required = true): ?string {
    if ($v === null || $v === '') {
        if ($required) throw new ModErr("$f is required");
        return null;
    }
    $s = (string)$v;
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) throw new ModErr("$f must be YYYY-MM-DD");
    return $s;
}

function mod_name(mixed $v, string $f, int $max = 80): string {
    $s = trim((string)($v ?? ''));
    if ($s === '' || mb_strlen($s) > $max) throw new ModErr("$f must be 1-$max characters");
    return $s;
}

// Encrypted text rule (same as api.php): with encryption on, only ciphertext; with it off, only plain text.
function mod_text(int $state, mixed $v, string $f, int $plainMax, bool $required = false): ?string {
    if ($v === null || trim((string)$v) === '') {
        if ($required) throw new ModErr("$f is required");
        return null;
    }
    $s = trim((string)$v);
    $cipher = is_encrypted_text($s);
    if ($state === 1 && !$cipher) throw new ModErr("$f: text encryption is on, so encrypt this in the browser first");
    if ($state !== 1 && $cipher) throw new ModErr("$f: text encryption is off, so send plain text");
    if (!$cipher && mb_strlen($s) > $plainMax) throw new ModErr("$f must be $plainMax characters or fewer");
    return $s;
}

function mod_points(mixed $v, string $f): ?int {
    return mod_int($v, $f, 0, 100, false);
}

function mod_bool(mixed $v): bool {
    return filter_var($v, FILTER_VALIDATE_BOOLEAN);
}

// Returns the row if the id belongs to this user (and to the given module type, when given).
function mod_row(PDO $p, int $uid, string $table, int $id, ?string $moduleType = null): array {
    $st = $p->prepare("SELECT * FROM $table WHERE user_id = ? AND id = ?");
    $st->execute([$uid, $id]);
    $row = $st->fetch();
    if (!$row) throw new ModErr('not found', 404);
    if ($moduleType !== null) mod_module_of_type($p, $uid, (int)$row['module_id'], $moduleType);
    return $row;
}

function mod_module_of_type(PDO $p, int $uid, int $moduleId, string $type): array {
    $st = $p->prepare('SELECT * FROM modules WHERE user_id = ? AND id = ?');
    $st->execute([$uid, $moduleId]);
    $m = $st->fetch();
    if (!$m) throw new ModErr('module not found', 404);
    if ($m['type'] !== $type) throw new ModErr("this module is a $m[type] module, not a $type module");
    return $m;
}

function mod_next_sort(PDO $p, string $table, int $uid, string $where = '1=1', array $params = []): int {
    $st = $p->prepare("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM $table WHERE user_id = ? AND $where");
    $st->execute(array_merge([$uid], $params));
    return (int)$st->fetchColumn();
}

// ---------- modules and point groups ----------

function mod_module_create(array $c): array {
    $in = $c['in'];
    $type = (string)($in['type'] ?? '');
    if (!in_array($type, ['tasks', 'goals', 'budget', 'checkin'], true)) {
        throw new ModErr('type must be tasks, goals, budget, or checkin');
    }
    $name = mod_name($in['name'] ?? null, 'name');
    $settings = is_array($in['settings'] ?? null) ? $in['settings'] : [];
    $sort = mod_next_sort($c['pdo'], 'modules', $c['uid']);
    $st = $c['pdo']->prepare('INSERT INTO modules (user_id, type, name, settings, sort_order) VALUES (?,?,?,?,?)');
    $st->execute([$c['uid'], $type, $name, json_encode($settings, JSON_UNESCAPED_SLASHES), $sort]);
    return ['id' => (int)$c['pdo']->lastInsertId()];
}

function mod_module_update(array $c): array {
    $in = $c['in'];
    $id = mod_int($in['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'modules', $id);
    $sets = []; $params = [];
    if (array_key_exists('name', $in)) { $sets[] = 'name = ?'; $params[] = mod_name($in['name'], 'name'); }
    if (array_key_exists('settings', $in)) {
        if (!is_array($in['settings'])) throw new ModErr('settings must be an object');
        $sets[] = 'settings = ?'; $params[] = json_encode($in['settings'], JSON_UNESCAPED_SLASHES);
    }
    if (array_key_exists('point_group_id', $in)) {
        $group = $in['point_group_id'] === null ? null : mod_int($in['point_group_id'], 'point_group_id', 1, PHP_INT_MAX);
        if ($group !== null) mod_row($c['pdo'], $c['uid'], 'point_groups', $group);
        $sets[] = 'point_group_id = ?'; $params[] = $group;
    }
    if (array_key_exists('active', $in)) { $sets[] = 'active = ?'; $params[] = mod_bool($in['active']) ? 1 : 0; }
    if (array_key_exists('sort_order', $in)) { $sets[] = 'sort_order = ?'; $params[] = mod_int($in['sort_order'], 'sort_order', 0, 100000); }
    if (!$sets) throw new ModErr('nothing to update');
    $params[] = $c['uid']; $params[] = $id;
    $c['pdo']->prepare('UPDATE modules SET ' . implode(', ', $sets) . ' WHERE user_id = ? AND id = ?')->execute($params);
    return ['id' => $id];
}

// Delete children explicitly so their deletion triggers reach every synced device.
function mod_module_delete(array $c): array {
    $p = $c['pdo']; $uid = $c['uid'];
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($p, $uid, 'modules', $id);
    $q = $p->prepare('SELECT id FROM module_tasks WHERE user_id = ? AND module_id = ?');
    $q->execute([$uid, $id]);
    $taskIds = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    foreach (['module_task_completions', 'module_task_dismissals', 'module_task_moves'] as $table) {
        $p->prepare("DELETE child FROM $table child JOIN module_tasks parent ON parent.user_id = child.user_id AND parent.id = child.task_id WHERE parent.user_id = ? AND parent.module_id = ?")->execute([$uid, $id]);
    }
    foreach (['module_goal_checks', 'module_goal_weeks'] as $table) {
        $p->prepare("DELETE child FROM $table child JOIN module_goals parent ON parent.user_id = child.user_id AND parent.id = child.goal_id WHERE parent.user_id = ? AND parent.module_id = ?")->execute([$uid, $id]);
    }
    $p->prepare('DELETE child FROM migration_goal_map child JOIN module_goals parent ON parent.user_id = child.user_id AND parent.id = child.new_goal_id WHERE parent.user_id = ? AND parent.module_id = ?')->execute([$uid, $id]);
    foreach (['module_expenses', 'module_budget_periods', 'module_budget_categories'] as $table) {
        $p->prepare("DELETE child FROM $table child JOIN module_budgets parent ON parent.user_id = child.user_id AND parent.id = child.budget_id WHERE parent.user_id = ? AND parent.module_id = ?")->execute([$uid, $id]);
    }
    $p->prepare('DELETE child FROM module_checkin_entries child JOIN module_checkins parent ON parent.user_id = child.user_id AND parent.id = child.checkin_id WHERE parent.user_id = ? AND parent.module_id = ?')->execute([$uid, $id]);
    foreach (['module_tasks', 'module_task_point_rules', 'module_points_goals', 'module_goals', 'module_goal_categories', 'module_budgets', 'module_checkins'] as $table) {
        $p->prepare("DELETE FROM $table WHERE user_id = ? AND module_id = ?")->execute([$uid, $id]);
    }
    $p->prepare('DELETE FROM modules WHERE user_id = ? AND id = ?')->execute([$uid, $id]);
    return ['id' => $id, 'deleted_task_ids' => $taskIds];
}

function mod_point_group_create(array $c): array {
    $name = mod_name($c['in']['name'] ?? null, 'name');
    $sort = mod_next_sort($c['pdo'], 'point_groups', $c['uid']);
    $c['pdo']->prepare('INSERT INTO point_groups (user_id, name, sort_order) VALUES (?,?,?)')->execute([$c['uid'], $name, $sort]);
    return ['id' => (int)$c['pdo']->lastInsertId()];
}

function mod_point_group_update(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'point_groups', $id);
    $name = mod_name($c['in']['name'] ?? null, 'name');
    $c['pdo']->prepare('UPDATE point_groups SET name = ? WHERE user_id = ? AND id = ?')->execute([$name, $c['uid'], $id]);
    return ['id' => $id];
}

function mod_point_group_delete(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'point_groups', $id);
    $c['pdo']->prepare('UPDATE modules SET point_group_id = NULL WHERE user_id = ? AND point_group_id = ?')->execute([$c['uid'], $id]);
    $c['pdo']->prepare('DELETE FROM point_groups WHERE user_id = ? AND id = ?')->execute([$c['uid'], $id]);
    return ['id' => $id];
}

// ---------- tasks ----------

// repeat_rule: { type: "every_n_days", n } | { type: "weekdays", days: [0..6] } | { type: "monthly", day: 1..31 }
function mod_repeat_rule(mixed $v, ?string $dueDate): ?string {
    if ($v === null) return null;
    if (!is_array($v)) throw new ModErr('repeat_rule must be an object');
    switch ($v['type'] ?? '') {
        case 'every_n_days':
            if ($dueDate === null) throw new ModErr('every N days needs a due date to start from');
            $n = mod_int($v['n'] ?? null, 'repeat n', 1, 366);
            return json_encode(['type' => 'every_n_days', 'n' => $n]);
        case 'weekdays':
            $days = $v['days'] ?? null;
            if (!is_array($days) || !$days) throw new ModErr('weekdays needs at least one day');
            $clean = [];
            foreach ($days as $d) $clean[] = mod_int($d, 'weekday', 0, 6);
            $clean = array_values(array_unique($clean));
            sort($clean);
            return json_encode(['type' => 'weekdays', 'days' => $clean]);
        case 'monthly':
            return json_encode(['type' => 'monthly', 'day' => mod_int($v['day'] ?? null, 'monthly day', 1, 31)]);
        default:
            throw new ModErr('repeat_rule type must be every_n_days, weekdays, or monthly');
    }
}

function mod_task_create(array $c): array {
    $in = $c['in'];
    $moduleId = mod_int($in['module_id'] ?? null, 'module_id', 1, PHP_INT_MAX);
    mod_module_of_type($c['pdo'], $c['uid'], $moduleId, 'tasks');
    $title = mod_text($c['state'], $in['title'] ?? null, 'title', 255, true);
    $notes = mod_text($c['state'], $in['notes'] ?? null, 'notes', 5000);
    $points = mod_points($in['points'] ?? null, 'points');
    $source = in_array($in['points_source'] ?? null, ['manual', 'rule'], true) ? $in['points_source'] : null;
    $due = mod_date($in['due_date'] ?? null, 'due_date', false);
    $rule = mod_repeat_rule($in['repeat_rule'] ?? null, $due);
    // New tasks go at the top of this module's order. Keep existing relative order.
    $c['pdo']->prepare('UPDATE module_tasks SET sort_order = sort_order + 1 WHERE user_id = ? AND module_id = ? AND active = 1')
        ->execute([$c['uid'], $moduleId]);
    $c['pdo']->prepare('INSERT INTO module_tasks (user_id, module_id, title, notes, points, points_source, due_date, repeat_rule, sort_order)
                        VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$c['uid'], $moduleId, $title, $notes, $points, $source, $due, $rule, 0]);
    return ['id' => (int)$c['pdo']->lastInsertId()];
}

// Move a carried-over task to the selected day and place it at the top of the module.
function mod_task_move_today(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    $date = mod_date($c['in']['due_date'] ?? null, 'due_date');
    $task = mod_row($c['pdo'], $c['uid'], 'module_tasks', $id, 'tasks');
    if ($task['repeat_rule'] !== null) {
        $from = mod_date($c['in']['occurrence_date'] ?? null, 'occurrence_date');
        if ($from >= $date) throw new ModErr('Only an earlier occurrence can be carried to today.');
        $done = $c['pdo']->prepare('SELECT 1 FROM module_task_completions WHERE user_id = ? AND task_id = ? AND occurrence_date = ?');
        $done->execute([$c['uid'], $id, $from]);
        if ($done->fetchColumn()) throw new ModErr('That occurrence is already complete.');
        $c['pdo']->prepare('INSERT INTO module_task_moves (user_id, task_id, from_date, to_date) VALUES (?,?,?,?)
                            ON DUPLICATE KEY UPDATE to_date = VALUES(to_date)')
            ->execute([$c['uid'], $id, $from, $date]);
        return ['id' => $id, 'occurrence_date' => $from, 'due_date' => $date];
    }
    $c['pdo']->prepare('UPDATE module_tasks SET sort_order = sort_order + 1 WHERE user_id = ? AND module_id = ? AND active = 1 AND id <> ?')
        ->execute([$c['uid'], (int)$task['module_id'], $id]);
    $c['pdo']->prepare('UPDATE module_tasks SET due_date = ?, sort_order = 0 WHERE user_id = ? AND id = ?')
        ->execute([$date, $c['uid'], $id]);
    return ['id' => $id, 'due_date' => $date, 'sort_order' => 0];
}

function mod_task_update(array $c): array {
    $in = $c['in'];
    $id = mod_int($in['id'] ?? null, 'id', 1, PHP_INT_MAX);
    $row = mod_row($c['pdo'], $c['uid'], 'module_tasks', $id, 'tasks');
    $sets = []; $params = [];
    if (array_key_exists('title', $in)) { $sets[] = 'title = ?'; $params[] = mod_text($c['state'], $in['title'], 'title', 255, true); }
    if (array_key_exists('notes', $in)) { $sets[] = 'notes = ?'; $params[] = mod_text($c['state'], $in['notes'], 'notes', 5000); }
    if (array_key_exists('points', $in)) { $sets[] = 'points = ?'; $params[] = mod_points($in['points'], 'points'); }
    if (array_key_exists('points_source', $in)) {
        $sets[] = 'points_source = ?';
        $params[] = in_array($in['points_source'], ['manual', 'rule'], true) ? $in['points_source'] : null;
    }
    $due = array_key_exists('due_date', $in) ? mod_date($in['due_date'], 'due_date', false) : $row['due_date'];
    if (array_key_exists('due_date', $in)) { $sets[] = 'due_date = ?'; $params[] = $due; }
    if (array_key_exists('repeat_rule', $in)) { $sets[] = 'repeat_rule = ?'; $params[] = mod_repeat_rule($in['repeat_rule'], $due); }
    if (array_key_exists('sort_order', $in)) { $sets[] = 'sort_order = ?'; $params[] = mod_int($in['sort_order'], 'sort_order', 0, 100000); }
    if (!$sets) throw new ModErr('nothing to update');
    $params[] = $c['uid']; $params[] = $id;
    $c['pdo']->prepare('UPDATE module_tasks SET ' . implode(', ', $sets) . ' WHERE user_id = ? AND id = ?')->execute($params);
    return ['id' => $id];
}

// Removing a task ends its series and open occurrences. History stays (inactive, not deleted).
function mod_task_remove(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_tasks', $id, 'tasks');
    $c['pdo']->prepare('UPDATE module_tasks SET active = 0 WHERE user_id = ? AND id = ?')->execute([$c['uid'], $id]);
    return ['id' => $id];
}

// Saves the order of a tasks module. The listed tasks come first, in the order given; the rest keep their order after them.
function mod_task_reorder(array $c): array {
    $moduleId = mod_int($c['in']['module_id'] ?? null, 'module_id', 1, PHP_INT_MAX);
    mod_module_of_type($c['pdo'], $c['uid'], $moduleId, 'tasks');
    $given = $c['in']['ids'] ?? null;
    if (!is_array($given) || count($given) > 500) throw new ModErr('ids must be a list of up to 500 tasks');
    $ids = [];
    foreach ($given as $g) $ids[] = mod_int($g, 'id', 1, PHP_INT_MAX);
    $ids = array_values(array_unique($ids));
    $st = $c['pdo']->prepare('SELECT id FROM module_tasks WHERE user_id = ? AND module_id = ? AND active = 1 ORDER BY sort_order, id');
    $st->execute([$c['uid'], $moduleId]);
    $all = array_map('intval', array_column($st->fetchAll(), 'id'));
    foreach ($ids as $id) {
        if (!in_array($id, $all, true)) throw new ModErr('a task is not in this module', 404);
    }
    $order = array_values(array_merge($ids, array_diff($all, $ids)));
    $upd = $c['pdo']->prepare('UPDATE module_tasks SET sort_order = ? WHERE user_id = ? AND id = ?');
    foreach ($order as $i => $id) $upd->execute([$i + 1, $c['uid'], $id]);
    return ['module_id' => $moduleId, 'count' => count($order)];
}

// Single (non-repeating) task: its own done state.
function mod_task_set_done(array $c): array {
    $in = $c['in'];
    $id = mod_int($in['id'] ?? null, 'id', 1, PHP_INT_MAX);
    $row = mod_row($c['pdo'], $c['uid'], 'module_tasks', $id, 'tasks');
    if ($row['repeat_rule'] !== null) throw new ModErr('repeating tasks are completed by occurrence');
    $done = mod_bool($in['done'] ?? false);
    $on = $done ? mod_date($in['completed_on'] ?? date('Y-m-d'), 'completed_on') : null;
    $c['pdo']->prepare('UPDATE module_tasks SET done = ?, completed_on = ? WHERE user_id = ? AND id = ?')
        ->execute([$done ? 1 : 0, $on, $c['uid'], $id]);
    return ['id' => $id, 'done' => $done];
}

// Repeating task: one occurrence done or undone. Points count on the completion day.
function mod_task_occurrence_set(array $c): array {
    $in = $c['in'];
    $id = mod_int($in['task_id'] ?? null, 'task_id', 1, PHP_INT_MAX);
    $row = mod_row($c['pdo'], $c['uid'], 'module_tasks', $id, 'tasks');
    if ($row['repeat_rule'] === null) throw new ModErr('this task does not repeat');
    $occ = mod_date($in['occurrence_date'] ?? null, 'occurrence_date');
    if (mod_bool($in['done'] ?? false)) {
        $points = mod_int($in['points_awarded'] ?? 0, 'points_awarded', 0, 100, false) ?? 0;
        $at = date('Y-m-d H:i:s');
        $c['pdo']->prepare('INSERT INTO module_task_completions (user_id, task_id, occurrence_date, completed_at, points_awarded)
                            VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE completed_at = VALUES(completed_at), points_awarded = VALUES(points_awarded)')
            ->execute([$c['uid'], $id, $occ, $at, $points]);
    } else {
        $c['pdo']->prepare('DELETE FROM module_task_completions WHERE user_id = ? AND task_id = ? AND occurrence_date = ?')
            ->execute([$c['uid'], $id, $occ]);
    }
    return ['task_id' => $id, 'occurrence_date' => $occ];
}

// The ✕ on the Day tab: dismisses one occurrence only. The series continues.
function mod_task_dismiss(array $c): array {
    $id = mod_int($c['in']['task_id'] ?? null, 'task_id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_tasks', $id, 'tasks');
    $occ = mod_date($c['in']['occurrence_date'] ?? null, 'occurrence_date');
    $c['pdo']->prepare('INSERT IGNORE INTO module_task_dismissals (user_id, task_id, occurrence_date) VALUES (?,?,?)')
        ->execute([$c['uid'], $id, $occ]);
    return ['task_id' => $id, 'occurrence_date' => $occ];
}

// ---------- goals in a week ----------

// A goal belongs to the weeks it is planned for. Removing it from a week keeps it for other weeks.
function mod_goal_week_add(array $c): array {
    $goal = mod_int($c['in']['goal_id'] ?? null, 'goal_id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_goals', $goal, 'goals');
    $week = mod_date($c['in']['week_start'] ?? null, 'week_start');
    $c['pdo']->prepare('INSERT IGNORE INTO module_goal_weeks (user_id, goal_id, week_start) VALUES (?,?,?)')
        ->execute([$c['uid'], $goal, $week]);
    return ['goal_id' => $goal, 'week_start' => $week];
}

function mod_goal_week_remove(array $c): array {
    $goal = mod_int($c['in']['goal_id'] ?? null, 'goal_id', 1, PHP_INT_MAX);
    $week = mod_date($c['in']['week_start'] ?? null, 'week_start');
    $c['pdo']->prepare('DELETE FROM module_goal_weeks WHERE user_id = ? AND goal_id = ? AND week_start = ?')
        ->execute([$c['uid'], $goal, $week]);
    return ['goal_id' => $goal, 'week_start' => $week];
}

// Links every active goal in one goals module from one week to another (for "copy last week").
function mod_goal_week_copy(array $c): array {
    $moduleId = mod_int($c['in']['module_id'] ?? null, 'module_id', 1, PHP_INT_MAX);
    mod_module_of_type($c['pdo'], $c['uid'], $moduleId, 'goals');
    $from = mod_date($c['in']['from_week'] ?? null, 'from_week');
    $to = mod_date($c['in']['to_week'] ?? null, 'to_week');
    $st = $c['pdo']->prepare('INSERT IGNORE INTO module_goal_weeks (user_id, goal_id, week_start)
                              SELECT w.user_id, w.goal_id, ? FROM module_goal_weeks w
                              JOIN module_goals g ON g.id = w.goal_id AND g.user_id = w.user_id
                              WHERE w.user_id = ? AND w.week_start = ? AND g.module_id = ? AND g.active = 1');
    $st->execute([$to, $c['uid'], $from, $moduleId]);
    $copied = $st->rowCount();
    $weekEnd = (new DateTimeImmutable($to))->modify('+6 days')->format('Y-m-d');
    $checks = $c['pdo']->prepare('SELECT goal_id, check_date FROM module_goal_checks WHERE user_id = ? AND check_date BETWEEN ? AND ? ORDER BY check_date');
    $checks->execute([$c['uid'], $to, $weekEnd]);
    $checkedDays = [];
    foreach ($checks->fetchAll() as $check) $checkedDays[(int)$check['goal_id']][] = $check['check_date'];
    $query = $c['pdo']->prepare('SELECT g.id, g.module_id, g.title, g.target_per_week, g.category_id, cat.name AS category
        FROM module_goal_weeks w JOIN module_goals g ON g.id = w.goal_id AND g.user_id = w.user_id
        LEFT JOIN module_goal_categories cat ON cat.id = g.category_id AND cat.user_id = g.user_id
        WHERE w.user_id = ? AND w.week_start = ? AND g.module_id = ? AND g.active = 1 ORDER BY g.id');
    $query->execute([$c['uid'], $to, $moduleId]);
    $goals = [];
    foreach ($query->fetchAll() as $goal) {
        $id = (int)$goal['id'];
        $days = $checkedDays[$id] ?? [];
        $goals[] = ['id' => $id, 'module_id' => (int)$goal['module_id'], 'title' => $goal['title'],
            'target_per_week' => (int)$goal['target_per_week'],
            'category_id' => $goal['category_id'] === null ? null : (int)$goal['category_id'],
            'category' => $goal['category'], 'week_count' => count($days), 'checked_days' => $days];
    }
    return ['copied' => $copied, 'week_start' => $to, 'goals' => $goals];
}

// ---------- task point rules ----------

function mod_task_rule_set(array $c): array {
    $in = $c['in'];
    $moduleId = mod_int($in['module_id'] ?? null, 'module_id', 1, PHP_INT_MAX);
    mod_module_of_type($c['pdo'], $c['uid'], $moduleId, 'tasks');
    $pattern = mod_name($in['pattern'] ?? null, 'pattern', 100);
    $points = mod_int($in['points'] ?? null, 'points', 0, 100);
    if (!empty($in['id'])) {
        $id = mod_int($in['id'], 'id', 1, PHP_INT_MAX);
        mod_row($c['pdo'], $c['uid'], 'module_task_point_rules', $id);
        $c['pdo']->prepare('UPDATE module_task_point_rules SET pattern = ?, points = ? WHERE user_id = ? AND id = ?')
            ->execute([$pattern, $points, $c['uid'], $id]);
        return ['id' => $id];
    }
    $c['pdo']->prepare('INSERT INTO module_task_point_rules (user_id, module_id, pattern, points) VALUES (?,?,?,?)')
        ->execute([$c['uid'], $moduleId, $pattern, $points]);
    return ['id' => (int)$c['pdo']->lastInsertId()];
}

function mod_task_rule_delete(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_task_point_rules', $id);
    $c['pdo']->prepare('DELETE FROM module_task_point_rules WHERE user_id = ? AND id = ?')->execute([$c['uid'], $id]);
    return ['id' => $id];
}

// ---------- goals ----------

function mod_goal_category_create(array $c): array {
    $moduleId = mod_int($c['in']['module_id'] ?? null, 'module_id', 1, PHP_INT_MAX);
    mod_module_of_type($c['pdo'], $c['uid'], $moduleId, 'goals');
    $name = mod_name($c['in']['name'] ?? null, 'name', 50);
    $sort = mod_next_sort($c['pdo'], 'module_goal_categories', $c['uid'], 'module_id = ?', [$moduleId]);
    $c['pdo']->prepare('INSERT INTO module_goal_categories (user_id, module_id, name, sort_order) VALUES (?,?,?,?)')
        ->execute([$c['uid'], $moduleId, $name, $sort]);
    return ['id' => (int)$c['pdo']->lastInsertId()];
}

function mod_goal_category_update(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_goal_categories', $id);
    $name = mod_name($c['in']['name'] ?? null, 'name', 50);
    $c['pdo']->prepare('UPDATE module_goal_categories SET name = ? WHERE user_id = ? AND id = ?')
        ->execute([$name, $c['uid'], $id]);
    return ['id' => $id];
}

function mod_goal_category_delete(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_goal_categories', $id);
    $c['pdo']->prepare('UPDATE module_goals SET category_id = NULL WHERE user_id = ? AND category_id = ?')->execute([$c['uid'], $id]);
    $c['pdo']->prepare('DELETE FROM module_goal_categories WHERE user_id = ? AND id = ?')->execute([$c['uid'], $id]);
    return ['id' => $id];
}

// A goal category must belong to the same goals module as the goal.
function mod_category_in_module(PDO $p, int $uid, int $category, int $moduleId): void {
    $row = mod_row($p, $uid, 'module_goal_categories', $category);
    if ((int)$row['module_id'] !== $moduleId) throw new ModErr('that category belongs to a different goals module');
}

function mod_goal_create(array $c): array {
    $in = $c['in'];
    $moduleId = mod_int($in['module_id'] ?? null, 'module_id', 1, PHP_INT_MAX);
    mod_module_of_type($c['pdo'], $c['uid'], $moduleId, 'goals');
    $title = mod_text($c['state'], $in['title'] ?? null, 'title', 255, true);
    $target = mod_int($in['target_per_week'] ?? null, 'target_per_week', 1, 7);
    $category = null;
    if (!empty($in['category_id'])) {
        $category = mod_int($in['category_id'], 'category_id', 1, PHP_INT_MAX);
        mod_category_in_module($c['pdo'], $c['uid'], $category, $moduleId);
    }
    $week = mod_date($in['week_start'] ?? null, 'week_start');
    $c['pdo']->prepare('INSERT INTO module_goals (user_id, module_id, title, target_per_week, category_id) VALUES (?,?,?,?,?)')
        ->execute([$c['uid'], $moduleId, $title, $target, $category]);
    $id = (int)$c['pdo']->lastInsertId();
    $c['pdo']->prepare('INSERT INTO module_goal_weeks (user_id, goal_id, week_start) VALUES (?,?,?)')
        ->execute([$c['uid'], $id, $week]);
    return ['id' => $id, 'week_start' => $week];
}

function mod_goal_update(array $c): array {
    $in = $c['in'];
    $id = mod_int($in['id'] ?? null, 'id', 1, PHP_INT_MAX);
    $row = mod_row($c['pdo'], $c['uid'], 'module_goals', $id, 'goals');
    $sets = []; $params = [];
    if (array_key_exists('title', $in)) { $sets[] = 'title = ?'; $params[] = mod_text($c['state'], $in['title'], 'title', 255, true); }
    if (array_key_exists('target_per_week', $in)) { $sets[] = 'target_per_week = ?'; $params[] = mod_int($in['target_per_week'], 'target_per_week', 1, 7); }
    if (array_key_exists('category_id', $in)) {
        $cat = $in['category_id'] === null ? null : mod_int($in['category_id'], 'category_id', 1, PHP_INT_MAX);
        if ($cat !== null) mod_category_in_module($c['pdo'], $c['uid'], $cat, (int)$row['module_id']);
        $sets[] = 'category_id = ?'; $params[] = $cat;
    }
    if (array_key_exists('active', $in)) { $sets[] = 'active = ?'; $params[] = mod_bool($in['active']) ? 1 : 0; }
    if (!$sets) throw new ModErr('nothing to update');
    $params[] = $c['uid']; $params[] = $id;
    $c['pdo']->prepare('UPDATE module_goals SET ' . implode(', ', $sets) . ' WHERE user_id = ? AND id = ?')->execute($params);
    return ['id' => $id];
}

function mod_goal_check_set(array $c): array {
    $in = $c['in'];
    $id = mod_int($in['goal_id'] ?? null, 'goal_id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_goals', $id, 'goals');
    $day = mod_date($in['check_date'] ?? null, 'check_date');
    if (mod_bool($in['checked'] ?? true)) {
        $c['pdo']->prepare('INSERT IGNORE INTO module_goal_checks (user_id, goal_id, check_date) VALUES (?,?,?)')
            ->execute([$c['uid'], $id, $day]);
    } else {
        $c['pdo']->prepare('DELETE FROM module_goal_checks WHERE user_id = ? AND goal_id = ? AND check_date = ?')
            ->execute([$c['uid'], $id, $day]);
    }
    return ['goal_id' => $id, 'check_date' => $day];
}

// ---------- budgets, categories, expenses ----------

function mod_budget_create(array $c): array {
    $in = $c['in'];
    $moduleId = mod_int($in['module_id'] ?? null, 'module_id', 1, PHP_INT_MAX);
    mod_module_of_type($c['pdo'], $c['uid'], $moduleId, 'budget');
    $name = mod_name($in['name'] ?? null, 'name');
    $period = in_array($in['period'] ?? null, ['weekly', 'monthly'], true) ? $in['period'] : null;
    if ($period === null) throw new ModErr('period must be weekly or monthly');
    $c['pdo']->prepare('INSERT INTO module_budgets (user_id, module_id, period, name) VALUES (?,?,?,?)')
        ->execute([$c['uid'], $moduleId, $period, $name]);
    $id = (int)$c['pdo']->lastInsertId();
    // A new budget starts from the default category list.
    $c['pdo']->prepare("INSERT INTO module_budget_categories (user_id, budget_id, name, sort_order)
                        VALUES (?,?,'Food',1),(?,?,'Rent',2),(?,?,'Transportation',3),(?,?,'Other',4)")
        ->execute([$c['uid'], $id, $c['uid'], $id, $c['uid'], $id, $c['uid'], $id]);
    $categories = $c['pdo']->prepare('SELECT id, budget_id, name, sort_order FROM module_budget_categories WHERE user_id = ? AND budget_id = ? ORDER BY sort_order');
    $categories->execute([$c['uid'], $id]);
    return ['id' => $id, 'categories' => $categories->fetchAll(PDO::FETCH_ASSOC)];
}

function mod_budget_update(array $c): array {
    $in = $c['in'];
    $id = mod_int($in['id'] ?? null, 'id', 1, PHP_INT_MAX);
    $st = $c['pdo']->prepare('SELECT b.id FROM module_budgets b WHERE b.user_id = ? AND b.id = ?');
    $st->execute([$c['uid'], $id]);
    if (!$st->fetch()) throw new ModErr('not found', 404);
    $sets = []; $params = [];
    if (array_key_exists('name', $in)) { $sets[] = 'name = ?'; $params[] = mod_name($in['name'], 'name'); }
    if (array_key_exists('period', $in)) {
        if (!in_array($in['period'], ['weekly', 'monthly'], true)) throw new ModErr('period must be weekly or monthly');
        $sets[] = 'period = ?'; $params[] = $in['period'];
    }
    if (!$sets) throw new ModErr('nothing to update');
    $params[] = $c['uid']; $params[] = $id;
    $c['pdo']->prepare('UPDATE module_budgets SET ' . implode(', ', $sets) . ' WHERE user_id = ? AND id = ?')->execute($params);
    return ['id' => $id];
}

function mod_budget_delete(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_budgets', $id);
    foreach (['module_expenses', 'module_budget_periods', 'module_budget_categories'] as $table) {
        $c['pdo']->prepare("DELETE FROM $table WHERE user_id = ? AND budget_id = ?")->execute([$c['uid'], $id]);
    }
    $c['pdo']->prepare('DELETE FROM module_budgets WHERE user_id = ? AND id = ?')->execute([$c['uid'], $id]);
    return ['id' => $id];
}

function mod_budget_period_set(array $c): array {
    $in = $c['in'];
    $budget = mod_int($in['budget_id'] ?? null, 'budget_id', 1, PHP_INT_MAX);
    $st = $c['pdo']->prepare('SELECT id FROM module_budgets WHERE user_id = ? AND id = ?');
    $st->execute([$c['uid'], $budget]);
    if (!$st->fetch()) throw new ModErr('budget not found', 404);
    $start = mod_date($in['period_start'] ?? null, 'period_start');
    if (($in['amount_cents'] ?? null) === null) {
        $c['pdo']->prepare('DELETE FROM module_budget_periods WHERE user_id = ? AND budget_id = ? AND period_start = ?')
            ->execute([$c['uid'], $budget, $start]);
    } else {
        $amount = mod_int($in['amount_cents'], 'amount_cents', 0, 100000000);
        $c['pdo']->prepare('INSERT INTO module_budget_periods (user_id, budget_id, period_start, amount_cents) VALUES (?,?,?,?)
                            ON DUPLICATE KEY UPDATE amount_cents = VALUES(amount_cents)')
            ->execute([$c['uid'], $budget, $start, $amount]);
    }
    return ['budget_id' => $budget, 'period_start' => $start];
}

function mod_budget_category_create(array $c): array {
    $in = $c['in'];
    $budget = mod_int($in['budget_id'] ?? null, 'budget_id', 1, PHP_INT_MAX);
    $st = $c['pdo']->prepare('SELECT id FROM module_budgets WHERE user_id = ? AND id = ?');
    $st->execute([$c['uid'], $budget]);
    if (!$st->fetch()) throw new ModErr('budget not found', 404);
    $name = mod_name($in['name'] ?? null, 'name', 50);
    $sort = mod_next_sort($c['pdo'], 'module_budget_categories', $c['uid'], 'budget_id = ?', [$budget]);
    $c['pdo']->prepare('INSERT INTO module_budget_categories (user_id, budget_id, name, sort_order) VALUES (?,?,?,?)')
        ->execute([$c['uid'], $budget, $name, $sort]);
    return ['id' => (int)$c['pdo']->lastInsertId()];
}

function mod_budget_category_update(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_budget_categories', $id);
    $name = mod_name($c['in']['name'] ?? null, 'name', 50);
    $c['pdo']->prepare('UPDATE module_budget_categories SET name = ? WHERE user_id = ? AND id = ?')
        ->execute([$name, $c['uid'], $id]);
    return ['id' => $id];
}

function mod_budget_category_delete(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_budget_categories', $id);
    $c['pdo']->prepare('UPDATE module_expenses SET category_id = NULL WHERE user_id = ? AND category_id = ?')
        ->execute([$c['uid'], $id]);
    $c['pdo']->prepare('DELETE FROM module_budget_categories WHERE user_id = ? AND id = ?')->execute([$c['uid'], $id]);
    return ['id' => $id];
}

// Each expense belongs to exactly one budget and may have one category from that budget.
function mod_expense_fields(array $c, array $in, int $budget): array {
    $date = mod_date($in['expense_date'] ?? null, 'expense_date');
    $amount = mod_int($in['amount_cents'] ?? null, 'amount_cents', -100000000, 100000000);
    if ($amount === 0) throw new ModErr('amount cannot be zero');
    $desc = mod_text($c['state'], $in['description'] ?? null, 'description', 255);
    $cat = null;
    if (!empty($in['category_id'])) {
        $cat = mod_int($in['category_id'], 'category_id', 1, PHP_INT_MAX);
        $st = $c['pdo']->prepare('SELECT id FROM module_budget_categories WHERE user_id = ? AND id = ? AND budget_id = ?');
        $st->execute([$c['uid'], $cat, $budget]);
        if (!$st->fetch()) throw new ModErr('that category belongs to a different budget');
    }
    return [$date, $amount, $desc, $cat];
}

function mod_expense_create(array $c): array {
    $budget = mod_int($c['in']['budget_id'] ?? null, 'budget_id', 1, PHP_INT_MAX);
    $st = $c['pdo']->prepare('SELECT id FROM module_budgets WHERE user_id = ? AND id = ?');
    $st->execute([$c['uid'], $budget]);
    if (!$st->fetch()) throw new ModErr('budget not found', 404);
    [$date, $amount, $desc, $cat] = mod_expense_fields($c, $c['in'], $budget);
    $c['pdo']->prepare('INSERT INTO module_expenses (user_id, budget_id, expense_date, amount_cents, description, category_id)
                        VALUES (?,?,?,?,?,?)')
        ->execute([$c['uid'], $budget, $date, $amount, $desc, $cat]);
    return ['id' => (int)$c['pdo']->lastInsertId()];
}

function mod_expense_update(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    $row = mod_row($c['pdo'], $c['uid'], 'module_expenses', $id);
    $budget = (int)$row['budget_id'];
    [$date, $amount, $desc, $cat] = mod_expense_fields($c, $c['in'], $budget);
    $c['pdo']->prepare('UPDATE module_expenses SET expense_date = ?, amount_cents = ?, description = ?, category_id = ?
                        WHERE user_id = ? AND id = ?')
        ->execute([$date, $amount, $desc, $cat, $c['uid'], $id]);
    return ['id' => $id];
}

function mod_expense_delete(array $c): array {
    $id = mod_int($c['in']['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_expenses', $id);
    $c['pdo']->prepare('DELETE FROM module_expenses WHERE user_id = ? AND id = ?')->execute([$c['uid'], $id]);
    return ['id' => $id];
}

// ---------- check-ins ----------

function mod_checkin_create(array $c): array {
    $in = $c['in'];
    $moduleId = mod_int($in['module_id'] ?? null, 'module_id', 1, PHP_INT_MAX);
    mod_module_of_type($c['pdo'], $c['uid'], $moduleId, 'checkin');
    $label = mod_name($in['label'] ?? null, 'label', 255);
    $points = mod_points($in['points'] ?? null, 'points');
    $c['pdo']->prepare('INSERT INTO module_checkins (user_id, module_id, label, points) VALUES (?,?,?,?)')
        ->execute([$c['uid'], $moduleId, $label, $points]);
    return ['id' => (int)$c['pdo']->lastInsertId()];
}

function mod_checkin_update(array $c): array {
    $in = $c['in'];
    $id = mod_int($in['id'] ?? null, 'id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_checkins', $id, 'checkin');
    $sets = []; $params = [];
    if (array_key_exists('label', $in)) { $sets[] = 'label = ?'; $params[] = mod_name($in['label'], 'label', 255); }
    if (array_key_exists('points', $in)) { $sets[] = 'points = ?'; $params[] = mod_points($in['points'], 'points'); }
    if (array_key_exists('active', $in)) { $sets[] = 'active = ?'; $params[] = mod_bool($in['active']) ? 1 : 0; }
    if (!$sets) throw new ModErr('nothing to update');
    $params[] = $c['uid']; $params[] = $id;
    $c['pdo']->prepare('UPDATE module_checkins SET ' . implode(', ', $sets) . ' WHERE user_id = ? AND id = ?')->execute($params);
    return ['id' => $id];
}

function mod_checkin_entry_set(array $c): array {
    $in = $c['in'];
    $id = mod_int($in['checkin_id'] ?? null, 'checkin_id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_checkins', $id, 'checkin');
    $day = mod_date($in['entry_date'] ?? null, 'entry_date');
    $points = mod_int($in['points'] ?? 0, 'points', 0, 1000, false) ?? 0;
    $detail = mod_text($c['state'], $in['detail'] ?? null, 'detail', 2000);
    $c['pdo']->prepare('INSERT INTO module_checkin_entries (user_id, checkin_id, entry_date, points, detail) VALUES (?,?,?,?,?)
                        ON DUPLICATE KEY UPDATE points = VALUES(points), detail = VALUES(detail)')
        ->execute([$c['uid'], $id, $day, $points, $detail]);
    return ['checkin_id' => $id, 'entry_date' => $day];
}

function mod_checkin_entry_clear(array $c): array {
    $id = mod_int($c['in']['checkin_id'] ?? null, 'checkin_id', 1, PHP_INT_MAX);
    mod_row($c['pdo'], $c['uid'], 'module_checkins', $id, 'checkin');
    $day = mod_date($c['in']['entry_date'] ?? null, 'entry_date');
    $c['pdo']->prepare('DELETE FROM module_checkin_entries WHERE user_id = ? AND checkin_id = ? AND entry_date = ?')
        ->execute([$c['uid'], $id, $day]);
    return ['checkin_id' => $id, 'entry_date' => $day];
}

// Weekly points goal for a tasks module. A null goal clears it.
function mod_points_goal_set(array $c): array {
    $moduleId = mod_int($c['in']['module_id'] ?? null, 'module_id', 1, PHP_INT_MAX);
    mod_module_of_type($c['pdo'], $c['uid'], $moduleId, 'tasks');
    $week = mod_date($c['in']['week_start'] ?? null, 'week_start');
    $goal = $c['in']['points_goal'] ?? null;
    if ($goal === null || $goal === '') {
        $c['pdo']->prepare('DELETE FROM module_points_goals WHERE user_id = ? AND module_id = ? AND week_start = ?')
            ->execute([$c['uid'], $moduleId, $week]);
        return ['module_id' => $moduleId, 'week_start' => $week, 'points_goal' => null];
    }
    $points = mod_int($goal, 'points_goal', 0, 10000);
    $c['pdo']->prepare('INSERT INTO module_points_goals (user_id, module_id, week_start, points_goal) VALUES (?,?,?,?)
                        ON DUPLICATE KEY UPDATE points_goal = VALUES(points_goal)')
        ->execute([$c['uid'], $moduleId, $week, $points]);
    return ['module_id' => $moduleId, 'week_start' => $week, 'points_goal' => $points];
}

// ---------- text encryption for module fields ----------

// Converts module text fields between plain and ciphertext. Only rows still in the old form are
// changed, so a repeated batch does nothing. Allowed during an encryption migration (states 2 and 3).
function mod_text_bulk(array $c): array {
    $in = $c['in'];
    $direction = (string)($in['direction'] ?? '');
    if (!in_array($direction, ['encrypt', 'decrypt'], true)) throw new ModErr('direction must be encrypt or decrypt');
    $updates = $in['updates'] ?? null;
    if (!is_array($updates) || count($updates) > 100) throw new ModErr('updates must be a list of up to 100 items');
    $allowed = [
        'module_tasks' => ['title', 'notes'],
        'module_goals' => ['title'],
        'module_checkins' => ['label'],
        'module_checkin_entries' => ['detail'],
        'module_expenses' => ['description'],
    ];
    $changed = 0;
    foreach ($updates as $u) {
        if (!is_array($u)) throw new ModErr('invalid update');
        $table = (string)($u['table'] ?? '');
        $field = (string)($u['field'] ?? '');
        if (!isset($allowed[$table]) || !in_array($field, $allowed[$table], true)) throw new ModErr('invalid field');
        $value = $u['value'] ?? null;
        if (!is_string($value) || strlen($value) > 40000) throw new ModErr('invalid value');
        $cipher = is_encrypted_text($value);
        if ($direction === 'encrypt' && !$cipher) throw new ModErr('value must be ciphertext to encrypt');
        if ($direction === 'decrypt' && $cipher) throw new ModErr('value must be plain text to decrypt');
        if ($table === 'module_checkin_entries') {
            $id = mod_int($u['id'] ?? null, 'checkin_id', 1, PHP_INT_MAX);
            $day = mod_date($u['date'] ?? null, 'date');
            $where = 'checkin_id = ? AND entry_date = ?';
            $args = [$id, $day];
        } else {
            $id = mod_int($u['id'] ?? null, 'id', 1, PHP_INT_MAX);
            $where = 'id = ?';
            $args = [$id];
        }
        // Only rows still in the old form change.
        $form = $direction === 'encrypt' ? "COALESCE(LEFT($field, 5), '') <> 'sts1.'" : "LEFT($field, 5) = 'sts1.'";
        $st = $c['pdo']->prepare("UPDATE $table SET $field = ? WHERE user_id = ? AND $where AND $form");
        $st->execute(array_merge([$value, $c['uid']], $args));
        $changed += $st->rowCount();
    }
    return ['changed' => $changed];
}

// ---------- dispatch ----------

const MOD_ACTIONS = [
    'module_create' => 'mod_module_create',
    'module_update' => 'mod_module_update',
    'module_delete' => 'mod_module_delete',
    'point_group_create' => 'mod_point_group_create',
    'point_group_update' => 'mod_point_group_update',
    'point_group_delete' => 'mod_point_group_delete',
    'task_create' => 'mod_task_create',
    'task_update' => 'mod_task_update',
    'task_move_today' => 'mod_task_move_today',
    'task_remove' => 'mod_task_remove',
    'task_set_done' => 'mod_task_set_done',
    'task_reorder' => 'mod_task_reorder',
    'task_occurrence_set' => 'mod_task_occurrence_set',
    'task_dismiss' => 'mod_task_dismiss',
    'task_rule_set' => 'mod_task_rule_set',
    'task_rule_delete' => 'mod_task_rule_delete',
    'goal_category_create' => 'mod_goal_category_create',
    'goal_category_update' => 'mod_goal_category_update',
    'goal_category_delete' => 'mod_goal_category_delete',
    'goal_create' => 'mod_goal_create',
    'goal_update' => 'mod_goal_update',
    'goal_check_set' => 'mod_goal_check_set',
    'budget_create' => 'mod_budget_create',
    'budget_update' => 'mod_budget_update',
    'budget_delete' => 'mod_budget_delete',
    'budget_period_set' => 'mod_budget_period_set',
    'budget_category_create' => 'mod_budget_category_create',
    'budget_category_update' => 'mod_budget_category_update',
    'budget_category_delete' => 'mod_budget_category_delete',
    'expense_create' => 'mod_expense_create',
    'expense_update' => 'mod_expense_update',
    'expense_delete' => 'mod_expense_delete',
    'checkin_create' => 'mod_checkin_create',
    'checkin_update' => 'mod_checkin_update',
    'checkin_entry_set' => 'mod_checkin_entry_set',
    'checkin_entry_clear' => 'mod_checkin_entry_clear',
    'text_bulk' => 'mod_text_bulk',
    'points_goal_set' => 'mod_points_goal_set',
    'goal_week_add' => 'mod_goal_week_add',
    'goal_week_remove' => 'mod_goal_week_remove',
    'goal_week_copy' => 'mod_goal_week_copy',
];

$in = read_json();
$action = (string)($in['action'] ?? '');
if (!isset(MOD_ACTIONS[$action])) json_out(['error' => 'unknown action'], 400);

$pdo = db();
$uid = auth_user_id();
$state = (int)($GLOBALS['auth_user_row']['text_encryption_state'] ?? 0);
if (in_array($state, [2, 3], true) && $action !== 'text_bulk') json_out(['error' => 'encryption migration in progress; finish it in Account & Security'], 423);

// Idempotency, as in api.php: a repeated _mutation_id returns the saved response and writes nothing.
$mutationId = strtolower(trim((string)($in['_mutation_id'] ?? '')));
if ($mutationId !== '') {
    if (!preg_match('/^[a-f0-9-]{36}$/', $mutationId)) json_out(['error' => 'invalid mutation id'], 400);
    $seen = $pdo->prepare('SELECT response_json FROM client_mutations WHERE user_id = ? AND mutation_id = ?');
    $seen->execute([$uid, $mutationId]);
    $saved = $seen->fetchColumn();
    if (is_string($saved) && $saved !== '') {
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo $saved;
        exit;
    }
    $pdo->prepare('INSERT IGNORE INTO client_mutations (user_id, mutation_id) VALUES (?, ?)')->execute([$uid, $mutationId]);
}

try {
    $pdo->beginTransaction();
    $result = (MOD_ACTIONS[$action])(['pdo' => $pdo, 'uid' => $uid, 'state' => $state, 'in' => $in]);
    $payload = json_encode(['ok' => true] + $result, JSON_UNESCAPED_SLASHES);
    if ($mutationId !== '') {
        $pdo->prepare('UPDATE client_mutations SET response_json = ? WHERE user_id = ? AND mutation_id = ?')
            ->execute([$payload, $uid, $mutationId]);
    }
    $pdo->commit();
} catch (ModErr $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($mutationId !== '') {
        $pdo->prepare('DELETE FROM client_mutations WHERE user_id = ? AND mutation_id = ? AND response_json IS NULL')
            ->execute([$uid, $mutationId]);
    }
    json_out(['error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($mutationId !== '') {
        $pdo->prepare('DELETE FROM client_mutations WHERE user_id = ? AND mutation_id = ? AND response_json IS NULL')
            ->execute([$uid, $mutationId]);
    }
    error_log('modules-api failed: ' . $e->getMessage());
    json_out(['error' => 'server error'], 500);
}

http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo $payload;
exit;
