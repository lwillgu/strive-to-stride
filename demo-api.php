<?php
declare(strict_types=1);

// Read-only fixtures for the public demo. No database access or account data.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'demo is read-only']);
    exit;
}

function send_demo(array $data): never {
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function demo_date(string $candidate, string $fallback): string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidate)) return $fallback;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $candidate);
    return $d && $d->format('Y-m-d') === $candidate ? $candidate : $fallback;
}
function demo_week_start(string $date): string {
    return (new DateTimeImmutable($date))->modify('monday this week')->format('Y-m-d');
}
function demo_week_end(string $weekStart): string {
    return (new DateTimeImmutable($weekStart))->modify('+6 days')->format('Y-m-d');
}
function demo_week_summary(string $weekStart): array {
    return [
        'week_start' => $weekStart,
        'week_end' => demo_week_end($weekStart),
        'budget_cents' => 45000,
        'points_goal' => 40,
        'lms_points_goal' => 15,
        'lms_combine_points' => false,
        'lms_planned_points' => 0,
        'lms_done_points' => 0,
        'spent_cents' => 18350,
        'planned_points' => 36,
        'done_points' => 17,
    ];
}
function demo_goals(): array {
    return [
        ['id' => 1, 'type' => 'wellbeing', 'label' => 'Read scriptures', 'category' => 'Wellbeing', 'target_count' => 5, 'repeats_daily' => false, 'planned' => 5, 'completed' => 3, 'completed_count' => 3, 'completed_dates' => [date('Y-m-d', strtotime('monday this week')), date('Y-m-d', strtotime('wednesday this week')), date('Y-m-d', strtotime('today'))], 'completed_on' => date('Y-m-d')],
        ['id' => 2, 'type' => 'learning', 'label' => 'Study for class', 'category' => 'Learning', 'target_count' => 3, 'repeats_daily' => false, 'planned' => 3, 'completed' => 1, 'completed_count' => 1, 'completed_dates' => [date('Y-m-d', strtotime('tuesday this week'))], 'completed_on' => date('Y-m-d', strtotime('tuesday this week'))],
    ];
}
function demo_custom_modules(): array {
    return [[
        'id' => 1, 'name' => 'Wellness check-in', 'module_type' => 'daily_check',
        'items' => [
            ['id' => 101, 'label' => 'Take a walk', 'points' => 1, 'ask_detail' => false, 'checked' => true, 'detail' => '', 'earned' => 1],
            ['id' => 102, 'label' => 'Mood check', 'points' => 0, 'ask_detail' => true, 'checked' => true, 'detail' => 'Felt focused after getting outside.', 'earned' => 0],
            ['id' => 103, 'label' => 'Stretch', 'points' => 1, 'ask_detail' => false, 'checked' => false, 'detail' => '', 'earned' => 0],
        ],
    ]];
}

$today = date('Y-m-d');
$date = demo_date((string)($_GET['date'] ?? $today), $today);
$view = (string)($_GET['view'] ?? 'day');
$weekStart = demo_week_start($date);
$currentWeekStart = demo_week_start($today);
$weekEnd = demo_week_end($weekStart);

if ($view === 'ping') send_demo(['v' => 1, 'build' => 1]);

if ($view === 'settings') {
    send_demo([
        'rules' => [
            ['id' => 1, 'pattern' => 'read', 'points' => 2],
            ['id' => 2, 'pattern' => 'study', 'points' => 3],
            ['id' => 3, 'pattern' => 'exercise', 'points' => 2],
        ],
        'categories' => [
            ['id' => 1, 'name' => 'Groceries'], ['id' => 2, 'name' => 'Dining'], ['id' => 3, 'name' => 'Transport'], ['id' => 4, 'name' => 'Home'],
        ],
        'goal_types' => [['key' => 'wellbeing', 'label' => 'Wellbeing'], ['key' => 'learning', 'label' => 'Learning']],
        'day_layout' => 'modules', 'plan_layout' => 'modules',
        'day_module_order' => [], 'plan_module_order' => [],
        'day_module_layouts' => new stdClass(), 'plan_module_layouts' => new stdClass(),
        'week_starts_on' => 1,
        'external_api_enabled' => false, 'external_api_configured' => false,
        'username' => 'Demo account', 'has_password' => true, 'custom_modules' => demo_custom_modules(),
        'text_encryption_state' => 0, 'text_encryption_salt' => null,
        'text_encryption_check' => null, 'text_encryption_iterations' => 600000,
        'lms' => [
            'enabled' => false, 'use_task_point_rules' => true, 'combine_points' => false,
            'due_date_offset_days' => 0, 'sources' => [], 'exclude_rules' => [], 'point_rules' => [], 'task_rules' => [],
        ],
    ]);
}

if ($view === 'day') {
    $dayNumber = (int)(new DateTimeImmutable($date))->format('N');
    $tasks = [
        ['id' => 11, 'title' => 'Read a chapter', 'notes' => 'A quiet start to the morning routine.', 'task_date' => $date, 'points' => 2, 'points_source' => 'rule', 'done' => true],
        ['id' => 12, 'title' => 'Review project notes', 'notes' => 'Choose the next small step for the week.', 'task_date' => $date, 'points' => 3, 'points_source' => 'manual', 'done' => $dayNumber % 2 === 0],
        ['id' => 13, 'title' => 'Take a short walk', 'notes' => '', 'task_date' => $date, 'points' => 1, 'points_source' => 'rule', 'done' => false],
    ];
    $expenses = $date === $today ? [
        ['id' => 21, 'amount_cents' => 1249, 'description' => 'Groceries for the week', 'category' => 'Groceries'],
        ['id' => 22, 'amount_cents' => 850, 'description' => 'Lunch with a friend', 'category' => 'Dining'],
    ] : [
        ['id' => 23, 'amount_cents' => 675, 'description' => 'Bus fare', 'category' => 'Transport'],
    ];
    $goals = demo_goals();
    foreach ($goals as &$goal) {
        $goal['checked'] = in_array($date, $goal['completed_dates'], true);
    }
    unset($goal);
    $progress = [
        'points_today' => $date === $today ? 5 : 3,
        'points_before_today' => 12,
        'spent_before_today_cents' => 11900,
        'days_left' => max(1, (int)(new DateTimeImmutable($date))->diff(new DateTimeImmutable($weekEnd))->days + 1),
    ];
    send_demo([
        'date' => $date, 'tasks' => $tasks,
        'carried' => [['id' => 14, 'title' => 'Send a follow-up email', 'notes' => 'A sample carried-over task.', 'task_date' => (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d'), 'points' => 1, 'points_source' => 'manual', 'done' => false]],
        'expenses' => $expenses, 'goals' => $goals,
        'categories' => [['id' => 1, 'name' => 'Groceries'], ['id' => 2, 'name' => 'Dining'], ['id' => 3, 'name' => 'Transport'], ['id' => 4, 'name' => 'Home']],
        'week' => demo_week_summary($weekStart), 'day_progress' => $progress,
        'custom_modules' => demo_custom_modules(),
        'lms_enabled' => false, 'lms_assignments' => [],
        'day_module_order' => [], 'day_module_layouts' => new stdClass(),
    ]);
}

if ($view === 'week') {
    send_demo([
        'week' => demo_week_summary($weekStart),
        'current_week_start' => $currentWeekStart,
        'goals' => demo_goals(),
        'goal_types' => [['key' => 'wellbeing', 'label' => 'Wellbeing'], ['key' => 'learning', 'label' => 'Learning']],
        'lms_enabled' => false,
        'lms_assignments' => [],
        'plan_module_order' => [],
        'plan_module_layouts' => new stdClass(),
        'custom_modules' => [],
    ]);
}

if ($view === 'data') {
    $group = in_array((string)($_GET['group'] ?? 'week'), ['week', '4weeks', 'month'], true) ? (string)$_GET['group'] : 'week';
    $periods = [];
    if ($group === 'week') {
        $rangeStart = $weekStart; $rangeEnd = $weekEnd;
        for ($i = 0; $i < 7; $i++) {
            $d = (new DateTimeImmutable($rangeStart))->modify("+$i days");
            $periods[] = ['start' => $d->format('Y-m-d'), 'end' => $d->format('Y-m-d'), 'label' => $d->format('M j'), 'axis_label' => $d->format('j')];
        }
    } elseif ($group === '4weeks') {
        $rangeStart = (new DateTimeImmutable($weekStart))->modify('-21 days')->format('Y-m-d'); $rangeEnd = $weekEnd;
        for ($i = 0; $i < 4; $i++) {
            $start = (new DateTimeImmutable($rangeStart))->modify('+' . ($i * 7) . ' days'); $end = $start->modify('+6 days');
            $periods[] = ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d'), 'label' => $start->format('M j') . '–' . $end->format('j'), 'axis_label' => $start->format('M j')];
        }
    } else {
        $monthStart = (new DateTimeImmutable(substr($date, 0, 7) . '-01'));
        $monthEnd = $monthStart->modify('last day of this month');
        $rangeStart = $monthStart->format('Y-m-d'); $rangeEnd = $monthEnd->format('Y-m-d');
        $cursor = $monthStart;
        while ($cursor <= $monthEnd) {
            $monday = new DateTimeImmutable(demo_week_start($cursor->format('Y-m-d')));
            $s = $monday < $monthStart ? $monthStart : $monday;
            $sunday = $monday->modify('+6 days'); $e = $sunday > $monthEnd ? $monthEnd : $sunday;
            $periods[] = ['start' => $s->format('Y-m-d'), 'end' => $e->format('Y-m-d'), 'label' => $s->format('M j') . '–' . $e->format('j'), 'axis_label' => $s->format('j') . '–' . $e->format('j')];
            $cursor = $sunday->modify('+1 day');
        }
    }
    $pointsChart = []; $periodPoints = 0; $periodSpending = 0; $goalSum = 0; $hasGoal = false; $budgetSum = 0; $hasBudget = false;
    $budgetSeries = [
        ['id' => 1, 'name' => 'Groceries', 'series' => []],
        ['id' => 2, 'name' => 'Flexible spending', 'series' => []],
    ];
    foreach ($periods as $i => $period) {
        $pointValue = [2, 5, 0, 4, 3, 1, 6][$i % 7] + ($group === 'week' ? 0 : $i * 2);
        $spendValue = [1250, 0, 850, 2199, -500, 450, 0][$i % 7] + ($group === 'week' ? 0 : 300 * $i);
        $goal = $group === 'week' ? null : 40;
        $pointsChart[] = ['start' => $period['start'], 'label' => $period['label'], 'axis_label' => $period['axis_label'], 'value' => $pointValue, 'goal' => $goal];
        $periodDays = (int)(new DateTimeImmutable($period['start']))->diff(new DateTimeImmutable($period['end']))->days + 1;
        $grocerySpend = (int)round($spendValue * 0.68);
        $budgetSeries[0]['series'][] = ['start' => $period['start'], 'label' => $period['label'], 'axis_label' => $period['axis_label'],
            'value' => $grocerySpend, 'goal' => (int)round(54000 * $periodDays / 30)];
        $budgetSeries[1]['series'][] = ['start' => $period['start'], 'label' => $period['label'], 'axis_label' => $period['axis_label'],
            'value' => $spendValue - $grocerySpend, 'goal' => (int)round(18000 * $periodDays / 7)];
        $periodPoints += $pointValue; $periodSpending += $spendValue;
        if ($goal !== null) { $goalSum += $goal; $hasGoal = true; }
        $budgetSum += 45000; $hasBudget = true;
    }
    if ($group === 'week') { $goalSum = 40; $hasGoal = true; }
    $rangeLabel = $group === 'month'
        ? (new DateTimeImmutable(substr($date, 0, 7) . '-01'))->format('F Y')
        : (new DateTimeImmutable($rangeStart))->format('M j') . ' – ' . (new DateTimeImmutable($rangeEnd))->format('M j');
    send_demo([
        'range_start' => $rangeStart, 'range_end' => $rangeEnd, 'range_label' => $rangeLabel,
        'selected_week_start' => $weekStart, 'current_week_start' => $currentWeekStart,
        'by_category' => [
            ['category' => 'Groceries', 'cents' => 18450, 'refunds_cents' => 0, 'net_cents' => 18450],
            ['category' => 'Dining', 'cents' => 9600, 'refunds_cents' => 1200, 'net_cents' => 8400],
            ['category' => 'Transport', 'cents' => 4200, 'refunds_cents' => 0, 'net_cents' => 4200],
            ['category' => 'Home', 'cents' => 0, 'refunds_cents' => 2500, 'net_cents' => -2500],
        ],
        'goal_progress' => [['category' => 'Wellbeing', 'planned' => 10, 'completed' => 7], ['category' => 'Learning', 'planned' => 6, 'completed' => 4]],
        'points_group' => $group, 'points_chart' => $pointsChart, 'assignment_points_chart' => [],
        'lms_enabled' => false, 'lms_combine_points' => false,
        'budget_series' => $budgetSeries,
        'period_points' => $periodPoints, 'period_spending_cents' => $periodSpending,
        'period_points_goal' => $hasGoal ? $goalSum : null, 'period_budget_cents' => $hasBudget ? $budgetSum : null,
        'custom_modules' => [[
            'id' => 1, 'name' => 'Wellness check-in', 'removed' => false, 'total_checks' => 14, 'total_points' => 8, 'days_in_period' => count($periods) * ($group === 'week' ? 1 : 7),
            'items' => [['id' => 101, 'label' => 'Take a walk', 'removed' => false, 'days_checked' => 8], ['id' => 102, 'label' => 'Mood check', 'removed' => false, 'days_checked' => 6]],
            'series' => array_map(static fn(array $row): array => ['start' => $row['start'], 'label' => $row['label'], 'axis_label' => $row['axis_label'], 'value' => 2, 'points' => 1], $pointsChart),
            'details' => [['date' => $today, 'item' => 'Mood check', 'detail' => 'Felt focused after getting outside.']],
        ]],
    ]);
}

http_response_code(404);
send_demo(['error' => 'unknown demo view']);
