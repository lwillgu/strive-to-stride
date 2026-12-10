<?php
declare(strict_types=1);

// Read endpoint for the module tables (migration 27).
// GET modules-view.php?view=settings
// GET modules-view.php?view=day&date=YYYY-MM-DD
// Text fields come back as stored: ciphertext when encryption is on. The app decrypts them.
// Day calculations (carryover, occurrences, points) run here for now.

require __DIR__ . '/../../src/bootstrap.php';
require __DIR__ . '/../../src/helpers.php';

require_auth(true);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') json_out(['error' => 'method not allowed'], 405);

const MV_LOOKBACK_DAYS = 365;

function mv_week_start(string $date, int $startDow): string {
    $d = new DateTimeImmutable($date);
    $diff = ((int)$d->format('w') - $startDow + 7) % 7;
    return $d->modify("-$diff days")->format('Y-m-d');
}

// Start and end of the period that contains $date for a weekly or monthly budget.
function mv_period(string $budgetPeriod, string $date, int $startDow): array {
    if ($budgetPeriod === 'monthly') {
        $d = new DateTimeImmutable($date);
        return [$d->format('Y-m-01'), $d->format('Y-m-t')];
    }
    $start = mv_week_start($date, $startDow);
    return [$start, (new DateTimeImmutable($start))->modify('+6 days')->format('Y-m-d')];
}

function mv_decode(?string $json): array {
    if ($json === null || $json === '') return [];
    $v = json_decode($json, true);
    return is_array($v) ? $v : [];
}

// Does a repeating task's rule fall on $day? $due is the anchor (the first occurrence).
function mv_occurs(array $rule, string $due, string $day): bool {
    if ($day < $due) return false;
    $d = new DateTimeImmutable($day);
    switch ($rule['type'] ?? '') {
        case 'every_n_days':
            $n = max(1, (int)($rule['n'] ?? 1));
            return (int)(new DateTimeImmutable($due))->diff($d)->days % $n === 0;
        case 'weekdays':
            return in_array((int)$d->format('w'), array_map('intval', $rule['days'] ?? []), true);
        case 'monthly':
            $last = (int)$d->format('t');
            return (int)$d->format('j') === min((int)($rule['day'] ?? 1), $last);
    }
    return false;
}

function mv_settings(PDO $p, int $uid): array {
    // Migration 27 copied legacy custom modules into modules with legacy_key='custom:<id>'.
    // Their originals remain in custom_modules, which is still the source used by the UI.
    $modules = $p->prepare('SELECT id, type, name, settings, point_group_id, sort_order, active FROM modules WHERE user_id = ? AND (legacy_key IS NULL OR legacy_key NOT LIKE \'custom:%\') ORDER BY sort_order, id');
    $modules->execute([$uid]);
    $list = [];
    foreach ($modules->fetchAll() as $m) {
        $list[] = ['id' => (int)$m['id'], 'type' => $m['type'], 'name' => $m['name'],
            'settings' => mv_decode($m['settings']), 'point_group_id' => $m['point_group_id'] === null ? null : (int)$m['point_group_id'],
            'sort_order' => (int)$m['sort_order'], 'active' => (bool)$m['active']];
    }
    $prefQ = $p->prepare('SELECT day_module_order, plan_module_order, day_module_layouts, plan_module_layouts FROM users WHERE id = ?');
    $prefQ->execute([$uid]);
    $prefs = $prefQ->fetch() ?: [];
    $jsonList = static function ($value): array {
        $decoded = json_decode((string)($value ?? '[]'), true);
        return is_array($decoded) ? $decoded : [];
    };
    $q = function (string $sql, array $params) use ($p): array {
        $st = $p->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    };
    return [
        'day_module_order' => $jsonList($prefs['day_module_order'] ?? null),
        'plan_module_order' => $jsonList($prefs['plan_module_order'] ?? null),
        'day_module_layouts' => $jsonList($prefs['day_module_layouts'] ?? null),
        'plan_module_layouts' => $jsonList($prefs['plan_module_layouts'] ?? null),
        'modules' => $list,
        'point_groups' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'sort_order' => (int)$r['sort_order']],
            $q('SELECT id, name, sort_order FROM point_groups WHERE user_id = ? ORDER BY sort_order, id', [$uid])),
        'goal_categories' => array_map(fn($r) => ['id' => (int)$r['id'], 'module_id' => (int)$r['module_id'], 'name' => $r['name'], 'sort_order' => (int)$r['sort_order']],
            $q('SELECT id, module_id, name, sort_order FROM module_goal_categories WHERE user_id = ? ORDER BY sort_order, id', [$uid])),
        'budgets' => array_map(fn($r) => ['id' => (int)$r['id'], 'module_id' => (int)$r['module_id'], 'period' => $r['period'], 'name' => $r['name'],
            'categories' => [], 'periods' => []],
            $q('SELECT id, module_id, period, name FROM module_budgets WHERE user_id = ? ORDER BY id', [$uid])),
        'budget_categories' => array_map(fn($r) => ['id' => (int)$r['id'], 'budget_id' => (int)$r['budget_id'], 'name' => $r['name'], 'sort_order' => (int)$r['sort_order']],
            $q('SELECT id, budget_id, name, sort_order FROM module_budget_categories WHERE user_id = ? ORDER BY sort_order, id', [$uid])),
        'budget_periods' => array_map(fn($r) => ['budget_id' => (int)$r['budget_id'], 'period_start' => $r['period_start'], 'amount_cents' => (int)$r['amount_cents']],
            $q('SELECT budget_id, period_start, amount_cents FROM module_budget_periods WHERE user_id = ? ORDER BY period_start DESC LIMIT 200', [$uid])),
        'checkin_items' => array_map(fn($r) => ['id' => (int)$r['id'], 'module_id' => (int)$r['module_id'], 'label' => $r['label'],
            'points' => $r['points'] === null ? null : (int)$r['points'], 'active' => (bool)$r['active']],
            $q('SELECT id, module_id, label, points, active FROM module_checkins WHERE user_id = ? ORDER BY id', [$uid])),
        'task_rules' => array_map(fn($r) => ['id' => (int)$r['id'], 'module_id' => (int)$r['module_id'], 'pattern' => $r['pattern'], 'points' => (int)$r['points']],
            $q('SELECT id, module_id, pattern, points FROM module_task_point_rules WHERE user_id = ? ORDER BY id', [$uid])),
    ];
}

function mv_day(PDO $p, int $uid, string $date, int $startDow): array {
    $weekStart = mv_week_start($date, $startDow);
    $weekEnd = (new DateTimeImmutable($weekStart))->modify('+6 days')->format('Y-m-d');
    $lookFrom = (new DateTimeImmutable($date))->modify('-' . MV_LOOKBACK_DAYS . ' days')->format('Y-m-d');

    // Active modules and their settings.
    $mods = $p->prepare('SELECT id, type, name, settings, point_group_id FROM modules WHERE user_id = ? AND active = 1 AND (legacy_key IS NULL OR legacy_key NOT LIKE \'custom:%\') ORDER BY sort_order, id');
    $mods->execute([$uid]);
    $modules = [];
    foreach ($mods->fetchAll() as $m) {
        $settings = mv_decode($m['settings']);
        $modules[(int)$m['id']] = ['id' => (int)$m['id'], 'type' => $m['type'], 'name' => $m['name'],
            'point_group_id' => $m['point_group_id'] === null ? null : (int)$m['point_group_id'],
            'points_enabled' => !empty($settings['points_enabled']), 'points_default' => (int)($settings['points_default'] ?? 0),
            'settings' => $settings, 'day_done' => 0, 'day_possible' => 0, 'week_done' => 0, 'week_before' => 0];
    }

    // Aggregate weekly points once for all tasks. Avoid a query for each repeating task,
    // and include one-time tasks completed earlier in the week but no longer shown today.
    $weeklyRepeats = $p->prepare("SELECT t.module_id, COALESCE(SUM(c.points_awarded), 0) AS points,
                                         COALESCE(SUM(CASE WHEN c.occurrence_date < ? THEN c.points_awarded ELSE 0 END), 0) AS before_points
        FROM module_task_completions c
        JOIN module_tasks t ON t.id = c.task_id AND t.user_id = c.user_id
        WHERE c.user_id = ? AND c.occurrence_date BETWEEN ? AND ?
          AND t.active = 1 GROUP BY t.module_id");
    $weeklyRepeats->execute([$date, $uid, $weekStart, $weekEnd]);
    foreach ($weeklyRepeats->fetchAll() as $row) {
        $id = (int)$row['module_id'];
        if (isset($modules[$id]) && $modules[$id]['type'] === 'tasks' && $modules[$id]['points_enabled']
            && ($modules[$id]['settings']['dates_enabled'] ?? true) !== false) {
            $modules[$id]['week_done'] += (int)$row['points'];
            $modules[$id]['week_before'] += (int)$row['before_points'];
        }
    }
    $weeklySingles = $p->prepare("SELECT module_id, points, completed_on FROM module_tasks
        WHERE user_id = ? AND active = 1 AND repeat_rule IS NULL AND done = 1
          AND completed_on BETWEEN ? AND ?");
    $weeklySingles->execute([$uid, $weekStart, $weekEnd]);
    foreach ($weeklySingles->fetchAll() as $row) {
        $id = (int)$row['module_id'];
        if (isset($modules[$id]) && $modules[$id]['type'] === 'tasks' && $modules[$id]['points_enabled']) {
            if (($modules[$id]['settings']['dates_enabled'] ?? true) === false) continue;
            $points = $row['points'] === null ? $modules[$id]['points_default'] : (int)$row['points'];
            $modules[$id]['week_done'] += $points;
            if ($row['completed_on'] < $date) $modules[$id]['week_before'] += $points;
        }
    }

    // Tasks: open occurrences plus anything completed today.
    $taskRows = [];
    $timelessIds = [];
    foreach ($modules as $module) {
        if ($module['type'] === 'tasks' && array_key_exists('dates_enabled', $module['settings']) && $module['settings']['dates_enabled'] === false) {
            $timelessIds[] = (int)$module['id'];
        }
    }
    $timelessClause = $timelessIds ? ' OR t.module_id IN (' . implode(',', $timelessIds) . ')' : '';
    $tasks = $p->prepare('SELECT t.id, t.module_id, t.title, t.notes, t.points, t.points_source, t.sort_order, t.due_date, t.repeat_rule, t.done, t.completed_on
                          FROM module_tasks t JOIN modules m ON m.id = t.module_id AND m.user_id = t.user_id
                          WHERE t.user_id = ? AND t.active = 1 AND m.active = 1 AND m.type = \'tasks\'
                            AND (t.repeat_rule IS NOT NULL OR t.due_date IS NULL OR (t.done = 0 AND t.due_date <= ?)
                                 OR (t.done = 1 AND t.completed_on = ? AND (t.due_date IS NULL OR t.due_date <= ?))' . $timelessClause . ')
                          ORDER BY t.sort_order, t.id');
    $tasks->execute([$uid, $date, $date, $date]);
    $taskList = $tasks->fetchAll();

    $completions = []; $dismissed = []; $moves = [];
    if ($taskList) {
        $c = $p->prepare('SELECT task_id, occurrence_date, completed_at, points_awarded FROM module_task_completions
                          WHERE user_id = ? AND occurrence_date BETWEEN ? AND ?');
        $c->execute([$uid, $lookFrom, $date]);
        foreach ($c->fetchAll() as $r) $completions[$r['task_id'] . '|' . $r['occurrence_date']] = $r;
        $d = $p->prepare('SELECT task_id, occurrence_date FROM module_task_dismissals WHERE user_id = ? AND occurrence_date BETWEEN ? AND ?');
        $d->execute([$uid, $lookFrom, $date]);
        foreach ($d->fetchAll() as $r) $dismissed[$r['task_id'] . '|' . $r['occurrence_date']] = true;
        $mv = $p->prepare('SELECT task_id, from_date, to_date FROM module_task_moves
                           WHERE user_id = ? AND (from_date BETWEEN ? AND ? OR to_date BETWEEN ? AND ?)');
        $mv->execute([$uid, $lookFrom, $date, $lookFrom, $date]);
        foreach ($mv->fetchAll() as $r) $moves[$r['task_id'] . '|' . $r['from_date']] = $r['to_date'];
    }

    foreach ($taskList as $t) {
        $mod = $modules[(int)$t['module_id']] ?? null;
        if ($mod === null) continue;
        $possible = $mod['points_enabled'] ? ($t['points'] !== null ? (int)$t['points'] : $mod['points_default']) : null;
        $rule = mv_decode($t['repeat_rule']);
        $base = [
            'task_id' => (int)$t['id'], 'module_id' => (int)$t['module_id'], 'title' => $t['title'], 'notes' => $t['notes'],
            'points' => $t['points'] === null ? null : (int)$t['points'], 'points_source' => $t['points_source'],
            'sort_order' => (int)$t['sort_order'],
            'repeats' => $rule !== [], 'due_date' => $t['due_date'], 'points_possible' => $possible,
        ];
        if ($rule === []) {
            // A task module with dates disabled is a persistent checklist: its checked
            // state is not scoped to the date currently being viewed.
            if (array_key_exists('dates_enabled', $mod['settings']) && $mod['settings']['dates_enabled'] === false) {
                $taskRows[] = $base + ['occurrence_date' => $t['due_date'] ?? $date, 'done' => (bool)$t['done'],
                    'carried' => false, 'points_awarded' => null];
                continue;
            }
            // Single task: shown on its due date (or undated) while open, and on the day it was completed.
            $due = $t['due_date'] ?? $date;
            if ($due > $date) continue;
            $doneToday = (bool)$t['done'] && $t['completed_on'] === $date;
            if ((bool)$t['done'] && !$doneToday) continue;
            $taskRows[] = $base + ['occurrence_date' => $due, 'done' => (bool)$t['done'], 'carried' => $due < $date,
                'points_awarded' => $doneToday ? $possible : null];
            if ($doneToday && $possible !== null) $modules[$mod['id']]['day_done'] += $possible;
            if ($possible !== null) $modules[$mod['id']]['day_possible'] += $possible;
            continue;
        }
        // Repeating task: each completion belongs to its scheduled or moved occurrence date,
        // even if the user checked it off later.
        $due = $t['due_date'] ?? $date;
        $from = max($due, $lookFrom);
        for ($day = $from; $day <= $date; $day = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d')) {
            if (!mv_occurs($rule, $due, $day)) continue;
            $key = $t['id'] . '|' . $day;
            if (isset($dismissed[$key])) continue;
            $moveTo = $moves[$key] ?? null;
            if ($moveTo !== null && $moveTo <= $date) continue;
            $comp = $completions[$key] ?? null;
            if ($comp !== null && $day !== $date) continue;
            $doneToday = $comp !== null;
            $awarded = $doneToday ? (int)$comp['points_awarded'] : null;
            $taskRows[] = $base + ['occurrence_date' => $day, 'done' => $comp !== null, 'carried' => $day < $date,
                'points_awarded' => $awarded];
            if ($doneToday) $modules[$mod['id']]['day_done'] += $awarded;
            if ($possible !== null) $modules[$mod['id']]['day_possible'] += $possible;
        }
        foreach ($moves as $key => $moveTo) {
            if (!str_starts_with($key, $t['id'] . '|') || $moveTo > $date) continue;
            [$moveTaskId, $fromDay] = explode('|', $key, 2);
            if ((int)$moveTaskId !== (int)$t['id'] || $fromDay < $due || !mv_occurs($rule, $due, $fromDay)) continue;
            if (mv_occurs($rule, $due, $moveTo)) continue; // That day's normal occurrence already represents it.
            $moveKey = $t['id'] . '|' . $moveTo;
            if (isset($dismissed[$moveKey])) continue;
            $comp = $completions[$moveKey] ?? null;
            if ($comp !== null && $moveTo !== $date) continue;
            $awarded = $comp !== null ? (int)$comp['points_awarded'] : null;
            $taskRows[] = $base + ['occurrence_date' => $moveTo, 'done' => $comp !== null, 'carried' => $moveTo < $date,
                'points_awarded' => $awarded];
            if ($comp !== null) $modules[$mod['id']]['day_done'] += $awarded;
            if ($possible !== null) $modules[$mod['id']]['day_possible'] += $possible;
        }
    }

    // Goals planned for this week: this week's checks and today's check.
    $goals = [];
    $gq = $p->prepare('SELECT g.id, g.module_id, g.title, g.target_per_week, g.category_id, c.name AS category
                       FROM module_goals g JOIN modules m ON m.id = g.module_id AND m.user_id = g.user_id
                       JOIN module_goal_weeks gw ON gw.goal_id = g.id AND gw.user_id = g.user_id AND gw.week_start = ?
                       LEFT JOIN module_goal_categories c ON c.id = g.category_id AND c.user_id = g.user_id
                       WHERE g.user_id = ? AND g.active = 1 AND m.active = 1 AND m.type = \'goals\' ORDER BY g.id');
    $gq->execute([$weekStart, $uid]);
    $goalRows = $gq->fetchAll();
    $checks = [];
    if ($goalRows) {
        $ck = $p->prepare('SELECT goal_id, check_date FROM module_goal_checks WHERE user_id = ? AND check_date BETWEEN ? AND ? ORDER BY check_date');
        $ck->execute([$uid, $weekStart, $weekEnd]);
        foreach ($ck->fetchAll() as $r) $checks[(int)$r['goal_id']][] = $r['check_date'];
    }
    foreach ($goalRows as $g) {
        $days = $checks[(int)$g['id']] ?? [];
        $goals[] = ['id' => (int)$g['id'], 'module_id' => (int)$g['module_id'], 'title' => $g['title'],
            'target_per_week' => (int)$g['target_per_week'], 'category' => $g['category'],
            'week_count' => count($days), 'checked_days' => $days, 'checked_today' => in_array($date, $days, true)];
    }

    // Budgets: this period's amount, spending, categories, and today's expenses.
    $budgets = [];
    $bq = $p->prepare('SELECT b.id, b.module_id, b.period, b.name FROM module_budgets b JOIN modules m ON m.id = b.module_id AND m.user_id = b.user_id
                       WHERE b.user_id = ? AND m.active = 1 ORDER BY m.sort_order, b.id');
    $bq->execute([$uid]);
    $budgetRows = $bq->fetchAll();
    foreach ($budgetRows as $b) {
        [$start, $end] = mv_period($b['period'], $date, $startDow);
        $amt = $p->prepare('SELECT amount_cents FROM module_budget_periods WHERE user_id = ? AND budget_id = ? AND period_start = ?');
        $amt->execute([$uid, $b['id'], $start]);
        $amount = $amt->fetchColumn();
        $sp = $p->prepare('SELECT category_id, COALESCE(SUM(amount_cents), 0) AS spent FROM module_expenses
                           WHERE user_id = ? AND budget_id = ? AND expense_date BETWEEN ? AND ? GROUP BY category_id');
        $sp->execute([$uid, $b['id'], $start, $end]);
        $byCat = []; $spent = 0;
        foreach ($sp->fetchAll() as $r) {
            $byCat[$r['category_id'] === null ? 'none' : (int)$r['category_id']] = (int)$r['spent'];
            $spent += (int)$r['spent'];
        }
        $cats = $p->prepare('SELECT id, name FROM module_budget_categories WHERE user_id = ? AND budget_id = ? ORDER BY sort_order, id');
        $cats->execute([$uid, $b['id']]);
        $categories = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'spent_cents' => $byCat[(int)$r['id']] ?? 0], $cats->fetchAll());
        $ex = $p->prepare('SELECT e.id, e.amount_cents, e.description, e.category_id, c.name AS category FROM module_expenses e
                           LEFT JOIN module_budget_categories c ON c.id = e.category_id AND c.user_id = e.user_id
                           WHERE e.user_id = ? AND e.budget_id = ? AND e.expense_date = ? ORDER BY e.id');
        $ex->execute([$uid, $b['id'], $date]);
        $todays = array_map(fn($r) => ['id' => (int)$r['id'], 'amount_cents' => (int)$r['amount_cents'], 'description' => $r['description'],
            'category_id' => $r['category_id'] === null ? null : (int)$r['category_id'], 'category' => $r['category']], $ex->fetchAll());
        $budgets[] = ['id' => (int)$b['id'], 'module_id' => (int)$b['module_id'], 'name' => $b['name'], 'period' => $b['period'],
            'period_start' => $start, 'period_end' => $end,
            'amount_cents' => $amount === false ? null : (int)$amount, 'spent_cents' => $spent,
            'remaining_cents' => $amount === false ? null : (int)$amount - $spent,
            'categories' => $categories, 'expenses_today' => $todays];
    }

    // Check-ins: each active item with today's entry.
    $checkins = [];
    $cq = $p->prepare('SELECT i.id, i.module_id, i.label, i.points, e.points AS entry_points, e.detail
                       FROM module_checkins i JOIN modules m ON m.id = i.module_id AND m.user_id = i.user_id
                       LEFT JOIN module_checkin_entries e ON e.user_id = i.user_id AND e.checkin_id = i.id AND e.entry_date = ?
                       WHERE i.user_id = ? AND i.active = 1 AND m.active = 1 AND m.type = \'checkin\' ORDER BY i.id');
    $cq->execute([$date, $uid]);
    foreach ($cq->fetchAll() as $r) {
        $mod = $modules[(int)$r['module_id']] ?? null;
        if ($mod === null) continue;
        $possible = $r['points'] !== null ? (int)$r['points'] : null;
        $done = $r['entry_points'] !== null;
        $earned = $done ? (int)$r['entry_points'] : 0;
        if ($mod['points_enabled'] && $possible !== null) $modules[$mod['id']]['day_possible'] += $possible;
        if ($mod['points_enabled']) $modules[$mod['id']]['day_done'] += $earned;
        $checkins[] = ['id' => (int)$r['id'], 'module_id' => (int)$r['module_id'], 'label' => $r['label'],
            'points_possible' => $possible, 'done' => $done, 'points' => $done ? $earned : null, 'detail' => $r['detail']];
    }
    $weeklyCheckins = $p->prepare('SELECT i.module_id, COALESCE(SUM(e.points), 0) AS points
        FROM module_checkin_entries e JOIN module_checkins i ON i.id = e.checkin_id AND i.user_id = e.user_id
        WHERE e.user_id = ? AND e.entry_date BETWEEN ? AND ? AND i.active = 1 GROUP BY i.module_id');
    $weeklyCheckins->execute([$uid, $weekStart, $weekEnd]);
    foreach ($weeklyCheckins->fetchAll() as $row) {
        $id = (int)$row['module_id'];
        if (isset($modules[$id]) && $modules[$id]['type'] === 'checkin' && $modules[$id]['points_enabled']) {
            $modules[$id]['week_done'] += (int)$row['points'];
        }
    }

    // Point groups: totals across the modules in each group.
    $groups = $p->prepare('SELECT id, name FROM point_groups WHERE user_id = ? ORDER BY sort_order, id');
    $groups->execute([$uid]);
    $groupTotals = [];
    foreach ($groups->fetchAll() as $g) {
        $gt = ['id' => (int)$g['id'], 'name' => $g['name'], 'day_done' => 0, 'day_possible' => 0, 'week_done' => 0];
        foreach ($modules as $m) {
            if ($m['point_group_id'] !== (int)$g['id'] || !$m['points_enabled']) continue;
            $gt['day_done'] += $m['day_done']; $gt['day_possible'] += $m['day_possible']; $gt['week_done'] += $m['week_done'];
        }
        $groupTotals[] = $gt;
    }

    // Weekly points goal per tasks module.
    $pg = $p->prepare('SELECT module_id, points_goal FROM module_points_goals WHERE user_id = ? AND week_start = ?');
    $pg->execute([$uid, $weekStart]);
    $goalByModule = [];
    foreach ($pg->fetchAll() as $r) $goalByModule[(int)$r['module_id']] = (int)$r['points_goal'];
    foreach ($modules as $id => $m) $modules[$id]['week_goal'] = $goalByModule[$id] ?? null;

    return [
        'date' => $date, 'week_start' => $weekStart, 'week_end' => $weekEnd,
        'modules' => array_values($modules),
        'tasks' => $taskRows,
        'goals' => $goals,
        'budgets' => $budgets,
        'checkins' => $checkins,
        'point_groups' => $groupTotals,
    ];
}

// Every module text value, plain or encrypted. The browser decides which way to convert each one.
function mv_text_items(PDO $p, int $uid): array {
    $sources = [
        ["SELECT id, title AS value FROM module_tasks WHERE user_id = ? AND title <> ''", 'module_tasks', 'title'],
        ["SELECT id, notes AS value FROM module_tasks WHERE user_id = ? AND notes IS NOT NULL AND notes <> ''", 'module_tasks', 'notes'],
        ["SELECT id, title AS value FROM module_goals WHERE user_id = ? AND title <> ''", 'module_goals', 'title'],
        ["SELECT id, label AS value FROM module_checkins WHERE user_id = ? AND label <> ''", 'module_checkins', 'label'],
        ["SELECT id, description AS value FROM module_expenses WHERE user_id = ? AND description IS NOT NULL AND description <> ''", 'module_expenses', 'description'],
        ["SELECT checkin_id AS id, entry_date AS date, detail AS value FROM module_checkin_entries WHERE user_id = ? AND detail IS NOT NULL AND detail <> ''", 'module_checkin_entries', 'detail'],
    ];
    $items = [];
    foreach ($sources as [$sql, $table, $field]) {
        $st = $p->prepare($sql);
        $st->execute([$uid]);
        foreach ($st->fetchAll() as $r) {
            $item = ['table' => $table, 'id' => (int)$r['id'], 'field' => $field, 'value' => (string)$r['value']];
            if (isset($r['date'])) $item['date'] = $r['date'];
            $items[] = $item;
        }
    }
    return ['items' => $items];
}

// Plan data for one week: tasks modules (goal, planned and done points), repeating series, one-time tasks,
// goal modules and their goals, and budgets for the period that contains the week.
function mv_plan(PDO $p, int $uid, string $date, int $startDow): array {
    $ws = mv_week_start($date, $startDow);
    $we = (new DateTimeImmutable($ws))->modify('+6 days')->format('Y-m-d');
    $days = [];
    for ($d = $ws; $d <= $we; $d = (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) $days[] = $d;

    $mods = $p->prepare('SELECT id, type, name, settings, point_group_id FROM modules WHERE user_id = ? AND active = 1 AND (legacy_key IS NULL OR legacy_key NOT LIKE \'custom:%\') ORDER BY sort_order, id');
    $mods->execute([$uid]);
    $tasksModules = []; $goalModules = [];
    foreach ($mods->fetchAll() as $m) {
        $s = mv_decode($m['settings']);
        $row = ['id' => (int)$m['id'], 'name' => $m['name'], 'point_group_id' => $m['point_group_id'] === null ? null : (int)$m['point_group_id'], 'points_enabled' => !empty($s['points_enabled']),
            'points_default' => (int)($s['points_default'] ?? 0)];
        if ($m['type'] === 'tasks') $tasksModules[$row['id']] = $row + ['week_goal' => null, 'week_planned' => 0, 'week_done' => 0];
        if ($m['type'] === 'goals') $goalModules[] = $row;
    }

    $pg = $p->prepare('SELECT module_id, points_goal FROM module_points_goals WHERE user_id = ? AND week_start = ?');
    $pg->execute([$uid, $ws]);
    foreach ($pg->fetchAll() as $r) {
        if (isset($tasksModules[(int)$r['module_id']])) $tasksModules[(int)$r['module_id']]['week_goal'] = (int)$r['points_goal'];
    }

    // Repeating task points belong to the occurrence date selected by the user.
    $wd = $p->prepare('SELECT task_id, COALESCE(SUM(points_awarded), 0) AS pts FROM module_task_completions
                       WHERE user_id = ? AND occurrence_date BETWEEN ? AND ? GROUP BY task_id');
    $wd->execute([$uid, $ws, $we]);
    $weekDone = [];
    foreach ($wd->fetchAll() as $r) $weekDone[(int)$r['task_id']] = (int)$r['pts'];

    $tq = $p->prepare("SELECT t.id, t.module_id, t.title, t.notes, t.points, t.due_date, t.repeat_rule, t.done, t.completed_on
                       FROM module_tasks t JOIN modules m ON m.id = t.module_id AND m.user_id = t.user_id
                       WHERE t.user_id = ? AND t.active = 1 AND m.active = 1 AND m.type = 'tasks'
                         AND (t.repeat_rule IS NOT NULL OR t.due_date BETWEEN ? AND ?)
                       ORDER BY t.sort_order, t.id");
    $tq->execute([$uid, $ws, $we]);
    $series = []; $singles = [];
    foreach ($tq->fetchAll() as $t) {
        $mid = (int)$t['module_id'];
        if (!isset($tasksModules[$mid])) continue;
        $mod = $tasksModules[$mid];
        $eff = $mod['points_enabled'] ? ($t['points'] !== null ? (int)$t['points'] : $mod['points_default']) : null;
        $rule = mv_decode($t['repeat_rule']);
        if ($rule !== []) {
            $due = $t['due_date'] ?? $ws;
            $occ = 0;
            foreach ($days as $day) if (mv_occurs($rule, $due, $day)) $occ++;
            if ($eff !== null) $tasksModules[$mid]['week_planned'] += $occ * $eff;
            if ($eff !== null) $tasksModules[$mid]['week_done'] += $weekDone[(int)$t['id']] ?? 0;
            $series[] = ['id' => (int)$t['id'], 'module_id' => $mid, 'title' => $t['title'], 'notes' => $t['notes'],
                'points' => $t['points'] === null ? null : (int)$t['points'], 'points_effective' => $eff,
                'due_date' => $t['due_date'], 'rule' => $rule, 'occurrences_week' => $occ];
            continue;
        }
        // One-time task: listed in the week it is due.
        if ($t['due_date'] === null || $t['due_date'] < $ws || $t['due_date'] > $we) continue;
        $doneInWeek = (bool)$t['done'] && $t['completed_on'] !== null && $t['completed_on'] >= $ws && $t['completed_on'] <= $we;
        if ($eff !== null) {
            $tasksModules[$mid]['week_planned'] += $eff;
            if ($doneInWeek) $tasksModules[$mid]['week_done'] += $eff;
        }
        $singles[] = ['id' => (int)$t['id'], 'module_id' => $mid, 'title' => $t['title'], 'notes' => $t['notes'],
            'points' => $t['points'] === null ? null : (int)$t['points'], 'points_effective' => $eff,
            'due_date' => $t['due_date'], 'done' => (bool)$t['done']];
    }

    // Goals and this week's checks.
    $gq = $p->prepare("SELECT g.id, g.module_id, g.title, g.target_per_week, g.category_id, c.name AS category
                       FROM module_goals g JOIN modules m ON m.id = g.module_id AND m.user_id = g.user_id
                       JOIN module_goal_weeks gw ON gw.goal_id = g.id AND gw.user_id = g.user_id AND gw.week_start = ?
                       LEFT JOIN module_goal_categories c ON c.id = g.category_id AND c.user_id = g.user_id
                       WHERE g.user_id = ? AND g.active = 1 AND m.active = 1 AND m.type = 'goals' ORDER BY g.id");
    $gq->execute([$ws, $uid]);
    $goalRows = $gq->fetchAll();
    $checks = [];
    if ($goalRows) {
        $ck = $p->prepare('SELECT goal_id, check_date FROM module_goal_checks WHERE user_id = ? AND check_date BETWEEN ? AND ? ORDER BY check_date');
        $ck->execute([$uid, $ws, $we]);
        foreach ($ck->fetchAll() as $r) $checks[(int)$r['goal_id']][] = $r['check_date'];
    }
    $goals = [];
    foreach ($goalRows as $g) {
        $days2 = $checks[(int)$g['id']] ?? [];
        $goals[] = ['id' => (int)$g['id'], 'module_id' => (int)$g['module_id'], 'title' => $g['title'],
            'target_per_week' => (int)$g['target_per_week'], 'category_id' => $g['category_id'] === null ? null : (int)$g['category_id'],
            'category' => $g['category'], 'week_count' => count($days2), 'checked_days' => $days2];
    }

    // Budgets: the period that contains the week (weekly budgets use the week; monthly ones use its month).
    $budgets = [];
    $bq = $p->prepare('SELECT b.id, b.module_id, b.name, b.period FROM module_budgets b JOIN modules m ON m.id = b.module_id AND m.user_id = b.user_id
                       WHERE b.user_id = ? AND m.active = 1 ORDER BY m.sort_order, b.id');
    $bq->execute([$uid]);
    foreach ($bq->fetchAll() as $b) {
        [$start, $end] = mv_period($b['period'], $ws, $startDow);
        $amt = $p->prepare('SELECT amount_cents FROM module_budget_periods WHERE user_id = ? AND budget_id = ? AND period_start = ?');
        $amt->execute([$uid, $b['id'], $start]);
        $amount = $amt->fetchColumn();
        $sp = $p->prepare('SELECT COALESCE(SUM(amount_cents), 0) FROM module_expenses WHERE user_id = ? AND budget_id = ? AND expense_date BETWEEN ? AND ?');
        $sp->execute([$uid, $b['id'], $start, $end]);
        $spent = (int)$sp->fetchColumn();
        $budgets[] = ['id' => (int)$b['id'], 'module_id' => (int)$b['module_id'], 'name' => $b['name'], 'period' => $b['period'],
            'period_start' => $start, 'period_end' => $end, 'amount_cents' => $amount === false ? null : (int)$amount,
            'spent_cents' => $spent, 'remaining_cents' => $amount === false ? null : (int)$amount - $spent];
    }

    return [
        'week_start' => $ws, 'week_end' => $we,
        'tasks_modules' => array_values($tasksModules),
        'series' => $series, 'singles' => $singles,
        'goal_modules' => $goalModules, 'goals' => $goals,
        'budgets' => $budgets,
    ];
}

// Measures for one date range, per module. Mode is day, week, month, or custom (custom needs from and to).
function mv_data(PDO $p, int $uid, string $from, string $to): array {
    $days = [];
    for ($d = $from; $d <= $to; $d = (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) $days[] = $d;

    $mods = $p->prepare('SELECT id, type, name, settings, point_group_id FROM modules WHERE user_id = ? AND active = 1 AND (legacy_key IS NULL OR legacy_key NOT LIKE \'custom:%\') ORDER BY sort_order, id');
    $mods->execute([$uid]);
    $modules = [];
    foreach ($mods->fetchAll() as $m) {
        if ($m['type'] === 'lms') continue;
        $s = mv_decode($m['settings']);
        $modules[(int)$m['id']] = ['id' => (int)$m['id'], 'type' => $m['type'], 'name' => $m['name'],
            'point_group_id' => $m['point_group_id'] === null ? null : (int)$m['point_group_id'],
            'points_enabled' => !empty($s['points_enabled']), 'points_default' => (int)($s['points_default'] ?? 0),
            'data_measures' => isset($s['data_measures']) && is_array($s['data_measures']) ? array_values($s['data_measures']) : null,
            'dates_enabled' => ($s['dates_enabled'] ?? true) !== false,
            'completed' => 0, 'scheduled' => 0, 'open' => 0, 'done_points' => 0, 'planned_points' => 0,
            'checks' => 0, 'target' => 0, 'spent_cents' => 0, 'target_cents' => 0, 'entries' => 0, 'items' => []];
    }

    // Tasks: completions in range, scheduled occurrences, and open one-time tasks.
    $cq = $p->prepare('SELECT task_id, COUNT(*) AS n, COALESCE(SUM(points_awarded), 0) AS pts FROM module_task_completions
                       WHERE user_id = ? AND occurrence_date BETWEEN ? AND ? GROUP BY task_id');
    $cq->execute([$uid, $from, $to]);
    $comp = [];
    foreach ($cq->fetchAll() as $r) $comp[(int)$r['task_id']] = $r;
    $tq = $p->prepare("SELECT t.id, t.module_id, t.points, t.due_date, t.repeat_rule, t.done, t.completed_on
                       FROM module_tasks t JOIN modules m ON m.id = t.module_id AND m.user_id = t.user_id
                       WHERE t.user_id = ? AND t.active = 1 AND m.active = 1 AND m.type = 'tasks'");
    $tq->execute([$uid]);
    foreach ($tq->fetchAll() as $t) {
        $mid = (int)$t['module_id'];
        if (!isset($modules[$mid]) || !$modules[$mid]['dates_enabled']) continue;
        $mod = $modules[$mid];
        $eff = $mod['points_enabled'] ? ($t['points'] !== null ? (int)$t['points'] : $mod['points_default']) : null;
        $rule = mv_decode($t['repeat_rule']);
        if ($rule !== []) {
            $due = $t['due_date'] ?? $from;
            foreach ($days as $day) {
                if (!mv_occurs($rule, $due, $day)) continue;
                $modules[$mid]['scheduled']++;
                if ($eff !== null) $modules[$mid]['planned_points'] += $eff;
            }
            if (isset($comp[(int)$t['id']])) {
                $modules[$mid]['completed'] += (int)$comp[(int)$t['id']]['n'];
                $modules[$mid]['done_points'] += (int)$comp[(int)$t['id']]['pts'];
            }
            continue;
        }
        $due = $t['due_date'];
        if ($due !== null && $due >= $from && $due <= $to) {
            $modules[$mid]['scheduled']++;
            if ($eff !== null) $modules[$mid]['planned_points'] += $eff;
        }
        if ((bool)$t['done'] && $t['completed_on'] !== null && $t['completed_on'] >= $from && $t['completed_on'] <= $to) {
            $modules[$mid]['completed']++;
            if ($eff !== null) $modules[$mid]['done_points'] += $eff;
        }
        if (!(bool)$t['done'] && ($due === null || $due <= $to)) $modules[$mid]['open']++;
    }

    // Goals: checks in range against the target for each week the goal was planned in the range.
    $gw = $p->prepare('SELECT goal_id, COUNT(*) AS weeks FROM module_goal_weeks WHERE user_id = ? AND week_start BETWEEN DATE_SUB(?, INTERVAL 6 DAY) AND ? GROUP BY goal_id');
    $gw->execute([$uid, $from, $to]);
    $weeks = [];
    foreach ($gw->fetchAll() as $r) $weeks[(int)$r['goal_id']] = (int)$r['weeks'];
    $gc = $p->prepare('SELECT goal_id, COUNT(*) AS n FROM module_goal_checks WHERE user_id = ? AND check_date BETWEEN ? AND ? GROUP BY goal_id');
    $gc->execute([$uid, $from, $to]);
    $checks = [];
    foreach ($gc->fetchAll() as $r) $checks[(int)$r['goal_id']] = (int)$r['n'];
    $gq = $p->prepare("SELECT g.id, g.module_id, g.title, g.target_per_week FROM module_goals g JOIN modules m ON m.id = g.module_id AND m.user_id = g.user_id
                       WHERE g.user_id = ? AND g.active = 1 AND m.active = 1 AND m.type = 'goals' ORDER BY g.id");
    $gq->execute([$uid]);
    foreach ($gq->fetchAll() as $g) {
        $gid = (int)$g['id'];
        $mid = (int)$g['module_id'];
        if (!isset($modules[$mid]) || !isset($weeks[$gid])) continue;
        $target = (int)$g['target_per_week'] * $weeks[$gid];
        $done = $checks[$gid] ?? 0;
        $modules[$mid]['checks'] += $done;
        $modules[$mid]['target'] += $target;
        $modules[$mid]['items'][] = ['title' => $g['title'], 'checks' => $done, 'target' => $target];
    }

    // Budgets: include the full goal for every weekly/monthly budget period that
    // overlaps the selected range, including a period that began before $from.
    $bq = $p->prepare("SELECT b.id, b.module_id, b.name, b.period FROM module_budgets b JOIN modules m ON m.id = b.module_id AND m.user_id = b.user_id
                       WHERE b.user_id = ? AND m.active = 1 ORDER BY m.sort_order, b.id");
    $bq->execute([$uid]);
    foreach ($bq->fetchAll() as $b) {
        $mid = (int)$b['module_id'];
        if (!isset($modules[$mid])) continue;
        $sp = $p->prepare('SELECT COALESCE(SUM(amount_cents), 0) FROM module_expenses WHERE user_id = ? AND budget_id = ? AND expense_date BETWEEN ? AND ?');
        $sp->execute([$uid, $b['id'], $from, $to]);
        $spent = (int)$sp->fetchColumn();
        $periodOverlap = $b['period'] === 'monthly'
            ? 'period_start <= ? AND LAST_DAY(period_start) >= ?'
            : 'period_start <= ? AND DATE_ADD(period_start, INTERVAL 6 DAY) >= ?';
        $tg = $p->prepare("SELECT SUM(amount_cents) FROM module_budget_periods
                           WHERE user_id = ? AND budget_id = ? AND $periodOverlap");
        $tg->execute([$uid, $b['id'], $to, $from]);
        $targetValue = $tg->fetchColumn();
        $target = $targetValue === false || $targetValue === null ? null : (int)$targetValue;
        $modules[$mid]['spent_cents'] += $spent;
        if ($target !== null) $modules[$mid]['target_cents'] += $target;
        $modules[$mid]['items'][] = ['id' => (int)$b['id'], 'name' => $b['name'], 'spent_cents' => $spent, 'target_cents' => $target];
    }

    // Check-ins: entries and points in range.
    $ce = $p->prepare('SELECT i.module_id, COUNT(e.entry_date) AS n, COALESCE(SUM(e.points), 0) AS pts
                       FROM module_checkins i JOIN module_checkin_entries e ON e.user_id = i.user_id AND e.checkin_id = i.id AND e.entry_date BETWEEN ? AND ?
                       WHERE i.user_id = ? GROUP BY i.module_id');
    $ce->execute([$from, $to, $uid]);
    foreach ($ce->fetchAll() as $r) {
        $mid = (int)$r['module_id'];
        if (!isset($modules[$mid])) continue;
        $modules[$mid]['entries'] = (int)$r['n'];
        $modules[$mid]['done_points'] = (int)$r['pts'];
    }

    // Point groups: totals across the modules in each group.
    $groups = [];
    $goals = $p->prepare('SELECT module_id, points_goal FROM module_points_goals WHERE user_id = ? AND week_start BETWEEN DATE_SUB(?, INTERVAL 6 DAY) AND ?');
    $goals->execute([$uid, $from, $to]);
    $groupGoals = [];
    foreach ($goals->fetchAll() as $goal) $groupGoals[(int)$goal['module_id']] = ($groupGoals[(int)$goal['module_id']] ?? 0) + (int)$goal['points_goal'];
    $gr = $p->prepare('SELECT id, name FROM point_groups WHERE user_id = ? ORDER BY sort_order, id');
    $gr->execute([$uid]);
    foreach ($gr->fetchAll() as $g) {
        $t = ['id' => (int)$g['id'], 'name' => $g['name'], 'done_points' => 0, 'planned_points' => 0, 'target_points' => 0];
        foreach ($modules as $m) {
            if ($m['type'] !== 'tasks' || $m['point_group_id'] !== (int)$g['id'] || !$m['points_enabled']) continue;
            $t['done_points'] += $m['done_points'];
            $t['planned_points'] += $m['planned_points'];
        }
        foreach ($modules as $id => $mod) {
            if ($mod['type'] === 'tasks' && $mod['point_group_id'] === (int)$g['id'] && $mod['points_enabled']) {
                $t['target_points'] += $groupGoals[$id] ?? 0;
            }
        }
        $groups[] = $t;
    }

    return ['modules' => array_values($modules), 'point_groups' => $groups];
}

// Chart series for a range. Daily buckets for up to two weeks, weekly buckets (by the account's week start) otherwise.
function mv_series(PDO $p, int $uid, string $from, string $to, int $startDow): array {
    $span = (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
    $daily = $span <= 14;
    $buckets = [];
    if ($daily) {
        for ($d = $from; $d <= $to; $d = (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) {
            $labelDate = new DateTimeImmutable($d);
            $buckets[] = ['label' => $labelDate->format('D, M j'), 'axis_label' => $labelDate->format('D'),
                'from' => $d, 'to' => $d, 'week' => null];
        }
    } else {
        $ws = mv_week_start($from, $startDow);
        for ($w = $ws; $w <= $to; $w = (new DateTimeImmutable($w))->modify('+7 days')->format('Y-m-d')) {
            $we = (new DateTimeImmutable($w))->modify('+6 days')->format('Y-m-d');
            $labelDate = new DateTimeImmutable($w);
            $buckets[] = ['label' => $labelDate->format('M j'), 'axis_label' => $labelDate->format('M j'),
                'from' => $w < $from ? $from : $w, 'to' => $we > $to ? $to : $we, 'week' => $w];
        }
    }

    $dayPoints = []; $dayChecks = []; $daySpend = [];
    $cp = $p->prepare('SELECT occurrence_date AS d, COALESCE(SUM(points_awarded), 0) AS pts FROM module_task_completions
                       WHERE user_id = ? AND occurrence_date BETWEEN ? AND ? GROUP BY occurrence_date');
    $cp->execute([$uid, $from, $to]);
    foreach ($cp->fetchAll() as $r) $dayPoints[$r['d']] = ($dayPoints[$r['d']] ?? 0) + (int)$r['pts'];

    // One-time tasks completed in range count their module's points.
    $mods = $p->prepare("SELECT id, settings FROM modules WHERE user_id = ? AND type = 'tasks' AND (legacy_key IS NULL OR legacy_key NOT LIKE 'custom:%')");
    $mods->execute([$uid]);
    $modSettings = [];
    foreach ($mods->fetchAll() as $m) $modSettings[(int)$m['id']] = mv_decode($m['settings']);
    $st = $p->prepare("SELECT module_id, points, completed_on FROM module_tasks
                       WHERE user_id = ? AND active = 1 AND repeat_rule IS NULL AND done = 1 AND completed_on BETWEEN ? AND ?");
    $st->execute([$uid, $from, $to]);
    foreach ($st->fetchAll() as $t) {
        $cfg = $modSettings[(int)$t['module_id']] ?? [];
        if (empty($cfg['points_enabled']) || ($cfg['dates_enabled'] ?? true) === false) continue;
        $eff = $t['points'] !== null ? (int)$t['points'] : (int)($cfg['points_default'] ?? 0);
        $dayPoints[$t['completed_on']] = ($dayPoints[$t['completed_on']] ?? 0) + $eff;
    }

    $ck = $p->prepare('SELECT entry_date AS d, COALESCE(SUM(points), 0) AS pts FROM module_checkin_entries
                       WHERE user_id = ? AND entry_date BETWEEN ? AND ? GROUP BY entry_date');
    $ck->execute([$uid, $from, $to]);
    foreach ($ck->fetchAll() as $r) $dayPoints[$r['d']] = ($dayPoints[$r['d']] ?? 0) + (int)$r['pts'];

    $gc = $p->prepare('SELECT check_date AS d, COUNT(*) AS n FROM module_goal_checks WHERE user_id = ? AND check_date BETWEEN ? AND ? GROUP BY check_date');
    $gc->execute([$uid, $from, $to]);
    foreach ($gc->fetchAll() as $r) $dayChecks[$r['d']] = (int)$r['n'];

    $ex = $p->prepare('SELECT expense_date AS d, COALESCE(SUM(amount_cents), 0) AS cents FROM module_expenses
                       WHERE user_id = ? AND expense_date BETWEEN ? AND ? GROUP BY expense_date');
    $ex->execute([$uid, $from, $to]);
    foreach ($ex->fetchAll() as $r) $daySpend[$r['d']] = (int)$r['cents'];

    // Weekly targets, keyed by week start (goal targets and points goals).
    $weekChecks = []; $weekPoints = [];
    $wt = $p->prepare('SELECT gw.week_start AS ws, SUM(g.target_per_week) AS target FROM module_goal_weeks gw
                       JOIN module_goals g ON g.id = gw.goal_id AND g.user_id = gw.user_id
                       WHERE gw.user_id = ? AND gw.week_start BETWEEN DATE_SUB(?, INTERVAL 6 DAY) AND ? AND g.active = 1
                       GROUP BY gw.week_start');
    $wt->execute([$uid, $from, $to]);
    foreach ($wt->fetchAll() as $r) $weekChecks[$r['ws']] = (int)$r['target'];
    $wp = $p->prepare("SELECT pg.week_start AS ws, SUM(pg.points_goal) AS goal FROM module_points_goals pg
                       JOIN modules m ON m.id = pg.module_id AND m.user_id = pg.user_id
                       WHERE pg.user_id = ? AND pg.week_start BETWEEN DATE_SUB(?, INTERVAL 6 DAY) AND ? AND m.active = 1
                       GROUP BY pg.week_start");
    $wp->execute([$uid, $from, $to]);
    foreach ($wp->fetchAll() as $r) $weekPoints[$r['ws']] = (int)$r['goal'];

    // Per-budget spending and budget-goal pace for the Data charts. Goals are
    // spread over their own weekly/monthly period so each chart bucket has a
    // comparable target, including partial periods at the edges of a range.
    $budgetQ = $p->prepare("SELECT b.id, b.name, b.period FROM module_budgets b
                            JOIN modules m ON m.id = b.module_id AND m.user_id = b.user_id
                            WHERE b.user_id = ? AND m.active = 1 ORDER BY m.sort_order, b.id");
    $budgetQ->execute([$uid]);
    $budgetInfo = [];
    $budgetSeries = [];
    foreach ($budgetQ->fetchAll() as $b) {
        $id = (int)$b['id'];
        $budgetInfo[$id] = ['name' => $b['name'], 'period' => $b['period']];
        $budgetSeries[$id] = ['id' => $id, 'name' => $b['name'], 'spending' => [], 'goal' => []];
    }
    $budgetSpend = []; $budgetTargets = [];
    $budgetExpenseQ = $p->prepare('SELECT budget_id, expense_date, SUM(amount_cents) AS cents FROM module_expenses
                                   WHERE user_id = ? AND expense_date BETWEEN ? AND ? GROUP BY budget_id, expense_date');
    $budgetExpenseQ->execute([$uid, $from, $to]);
    foreach ($budgetExpenseQ->fetchAll() as $r) $budgetSpend[(int)$r['budget_id']][$r['expense_date']] = (int)$r['cents'];
    if ($budgetInfo) {
        $budgetTargetQ = $p->prepare('SELECT budget_id, period_start, amount_cents FROM module_budget_periods
                                      WHERE user_id = ? AND period_start BETWEEN DATE_SUB(?, INTERVAL 31 DAY) AND ?');
        $budgetTargetQ->execute([$uid, $from, $to]);
        foreach ($budgetTargetQ->fetchAll() as $r) $budgetTargets[(int)$r['budget_id']][] = $r;
    }

    $out = ['granularity' => $daily ? 'day' : 'week', 'labels' => [], 'axis_labels' => [], 'points' => [], 'point_goal' => [],
        'checks' => [], 'check_goal' => [], 'spending' => []];
    foreach ($buckets as $b) {
        $pts = 0; $n = 0; $cents = 0;
        for ($d = $b['from']; $d <= $b['to']; $d = (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) {
            $pts += $dayPoints[$d] ?? 0;
            $n += $dayChecks[$d] ?? 0;
            $cents += $daySpend[$d] ?? 0;
        }
        $out['labels'][] = $b['label'];
        $out['axis_labels'][] = $b['axis_label'];
        $out['points'][] = $pts;
        $out['checks'][] = $n;
        $out['spending'][] = $cents;
        $out['point_goal'][] = $daily ? null : ($weekPoints[$b['week']] ?? null);
        $out['check_goal'][] = $daily ? null : ($weekChecks[$b['week']] ?? null);
        foreach ($budgetInfo as $budgetId => $budget) {
            $budgetCents = 0; $budgetGoal = 0; $hasBudgetGoal = false;
            for ($d = $b['from']; $d <= $b['to']; $d = (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) {
                $budgetCents += $budgetSpend[$budgetId][$d] ?? 0;
            }
            foreach ($budgetTargets[$budgetId] ?? [] as $targetRow) {
                $periodStart = $targetRow['period_start'];
                $periodEnd = $budget['period'] === 'monthly'
                    ? (new DateTimeImmutable($periodStart))->modify('last day of this month')->format('Y-m-d')
                    : (new DateTimeImmutable($periodStart))->modify('+6 days')->format('Y-m-d');
                $overlapStart = max($periodStart, $b['from']);
                $overlapEnd = min($periodEnd, $b['to']);
                if ($overlapStart > $overlapEnd) continue;
                $periodDays = (int)(new DateTimeImmutable($periodStart))->diff(new DateTimeImmutable($periodEnd))->days + 1;
                $overlapDays = (int)(new DateTimeImmutable($overlapStart))->diff(new DateTimeImmutable($overlapEnd))->days + 1;
                $budgetGoal += (int)round((int)$targetRow['amount_cents'] * $overlapDays / $periodDays);
                $hasBudgetGoal = true;
            }
            $budgetSeries[$budgetId]['spending'][] = $budgetCents;
            $budgetSeries[$budgetId]['goal'][] = $hasBudgetGoal ? $budgetGoal : null;
        }
    }
    $out['budget_series'] = array_values($budgetSeries);
    return $out;
}

$view = (string)($_GET['view'] ?? '');
$uid = auth_user_id();
$pdo = db();
$startDow = (int)($GLOBALS['auth_user_row']['week_starts_on'] ?? 0);

if ($view === 'settings') {
    json_out(['ok' => true, 'view' => 'settings'] + mv_settings($pdo, $uid));
}
if ($view === 'plan') {
    $date = (string)($_GET['date'] ?? '');
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) json_out(['error' => 'date must be YYYY-MM-DD'], 400);
    $plan = mv_plan($pdo, $uid, $date, $startDow);
    json_out(['ok' => true, 'view' => 'plan'] + $plan + [
        'custom_modules' => custom_list_modules_for_week((string)$plan['week_start']),
    ]);
}
if ($view === 'data') {
    $mode = (string)($_GET['mode'] ?? 'week');
    $anchor = (string)($_GET['date'] ?? '');
    $d = DateTime::createFromFormat('!Y-m-d', $anchor);
    if (!$d || $d->format('Y-m-d') !== $anchor) json_out(['error' => 'date must be YYYY-MM-DD'], 400);
    if ($mode === 'day') { $from = $anchor; $to = $anchor; }
    elseif ($mode === 'week') { $from = mv_week_start($anchor, $startDow); $to = (new DateTimeImmutable($from))->modify('+6 days')->format('Y-m-d'); }
    elseif ($mode === '4weeks') {
        $currentStart = mv_week_start($anchor, $startDow);
        $from = (new DateTimeImmutable($currentStart))->modify('-21 days')->format('Y-m-d');
        $to = (new DateTimeImmutable($currentStart))->modify('+6 days')->format('Y-m-d');
    }
    elseif ($mode === 'month') { $from = $d->format('Y-m-01'); $to = $d->format('Y-m-t'); }
    elseif ($mode === 'custom') {
        $from = (string)($_GET['from'] ?? '');
        $to = (string)($_GET['to'] ?? '');
        $f = DateTime::createFromFormat('!Y-m-d', $from);
        $t = DateTime::createFromFormat('!Y-m-d', $to);
        if (!$f || !$t || $f->format('Y-m-d') !== $from || $t->format('Y-m-d') !== $to) json_out(['error' => 'from and to must be YYYY-MM-DD'], 400);
        if ($from > $to) json_out(['error' => 'from must be on or before to'], 400);
        if ((int)$f->diff($t)->days > 366) json_out(['error' => 'custom ranges are limited to one year'], 400);
    }
    else json_out(['error' => 'mode must be day, week, 4weeks, month, or custom'], 400);
    json_out(['ok' => true, 'view' => 'data', 'mode' => $mode, 'from' => $from, 'to' => $to]
        + mv_data($pdo, $uid, $from, $to) + ['series' => mv_series($pdo, $uid, $from, $to, $startDow)]);
}
if ($view === 'text_items') {
    json_out(['ok' => true] + mv_text_items($pdo, $uid));
}
if ($view === 'day') {
    $date = (string)($_GET['date'] ?? '');
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) json_out(['error' => 'date must be YYYY-MM-DD'], 400);
    json_out(['ok' => true, 'view' => 'day'] + mv_day($pdo, $uid, $date, $startDow) + [
        'custom_modules' => custom_modules_for_day($date),
    ]);
}
json_out(['error' => 'unknown view'], 400);
