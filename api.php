<?php
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';
require __DIR__ . '/../../src/helpers.php';

require_auth(true);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') handle_view();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'method not allowed'], 405);
    require_same_origin();
    $actionInput = read_json();
    $mutationId = (string)($actionInput['_mutation_id'] ?? '');
    if ($mutationId !== '') {
        if (!preg_match('/^[a-f0-9-]{36}$/i', $mutationId)) json_out(['error' => 'invalid mutation id'], 400);
        $uid = auth_user_id();
        $seen = db()->prepare('SELECT response_json FROM client_mutations WHERE user_id = ? AND mutation_id = ?');
        $seen->execute([$uid, $mutationId]);
        $savedResponse = $seen->fetchColumn();
        if (is_string($savedResponse) && $savedResponse !== '') {
            http_response_code(200); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
            echo $savedResponse; exit;
        }
        db()->prepare('INSERT IGNORE INTO client_mutations (user_id, mutation_id) VALUES (?, ?)')->execute([$uid, $mutationId]);
        $GLOBALS['client_mutation_context'] = ['uid' => $uid, 'id' => $mutationId];
    }
    $encryptionState = (int)($GLOBALS['auth_user_row']['text_encryption_state'] ?? 0);
    if ((string)($actionInput['action'] ?? '') === 'external_api_generate'
        && (int)($_SESSION['security_confirmed_until'] ?? 0) < time()) {
        json_out(['error' => 'Confirm your account password or passkey before generating an API key'], 403);
    }
    if (in_array((string)($actionInput['action'] ?? ''), ['text_encryption_begin', 'text_encryption_batch', 'text_encryption_finish'], true)
        && (int)($_SESSION['security_confirmed_until'] ?? 0) < time()) {
        json_out(['error' => 'Confirm your account password or passkey before changing encrypted data'], 403);
    }
    if (in_array($encryptionState, [2, 3], true) && !in_array((string)($actionInput['action'] ?? ''), ['text_encryption_batch', 'text_encryption_finish'], true)) {
        json_out(['error' => 'encryption migration in progress; finish it in Account & Security'], 423);
    }
    if ($encryptionState === 1 && !in_array((string)($actionInput['action'] ?? ''), ['text_encryption_batch', 'text_encryption_finish'], true)) {
        foreach (['notes', 'description', 'detail', 'assignment_title'] as $field) {
            $value = $actionInput[$field] ?? '';
            if (is_string($value) && trim($value) !== '' && !is_encrypted_text($value)) {
                json_out(['error' => 'text encryption is enabled; refresh and unlock before saving descriptions'], 409);
            }
        }
        foreach (($actionInput['assignments'] ?? []) as $assignment) {
            $value = is_array($assignment) ? ($assignment['assignment_title'] ?? '') : '';
            if (is_string($value) && trim($value) !== '' && !is_encrypted_text($value)) {
                json_out(['error' => 'text encryption is enabled; refresh and unlock before syncing assignments'], 409);
            }
        }
    }
    $returnDay = (string)($actionInput['_return_day'] ?? '');
    $actionName = (string)($actionInput['action'] ?? '');
    if ($returnDay !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $returnDay)
        && ($d = DateTime::createFromFormat('!Y-m-d', $returnDay)) && $d->format('Y-m-d') === $returnDay
        && !str_starts_with($actionName, 'text_encryption') && !str_starts_with($actionName, 'external_api')
        && $actionName !== 'week_starts_on_save') {
        $GLOBALS['return_day_date'] = $returnDay;
    }
    register_shutdown_function(function () {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();   // send the response before bookkeeping
        if (http_response_code() < 400) {
            try {
                bump_version();
                if (random_int(1, 50) === 1) {
                    db()->prepare('DELETE FROM client_mutations WHERE user_id = ? AND created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)')
                        ->execute([auth_user_id()]);
                }
            } catch (Throwable $e) { error_log($e->getMessage()); }
        }
    });
    handle_action($actionInput);
} catch (Throwable $e) {
    error_log($e->getMessage());
    json_out(['error' => 'server error'], 500);
}

function handle_view(): never {
    $view = $_GET['view'] ?? 'day';
    $pdo = db();
    $uid = auth_user_id();
    
    if ($view === 'ping') {
        json_out(['v' => data_version(), 'build' => build_id(__DIR__)]);
    }

    if ($view === 'settings') {
        $st = $pdo->prepare('SELECT id, pattern, points FROM point_rules WHERE user_id = ? ORDER BY pattern');
        $st->execute([$uid]);
        $rules = $st->fetchAll();
        foreach ($rules as &$r) { $r['id'] = (int)$r['id']; $r['points'] = (int)$r['points']; }
        $gq = $pdo->prepare('SELECT goal_key, label FROM user_goal_types WHERE user_id = ? AND active = 1 ORDER BY label');
        $gq->execute([$uid]);
        $goal_types = $gq->fetchAll();
        $gradeSettingsQuery = $pdo->prepare('SELECT enabled, canvas_base_url, (canvas_token_ciphertext IS NOT NULL AND CHAR_LENGTH(canvas_token_ciphertext) > 0) AS token_configured, gpa_scale FROM grades_settings WHERE user_id = ?');
        $gradeSettingsQuery->execute([$uid]);
        $gradeSettingsRow = $gradeSettingsQuery->fetch() ?: [];
        $gradeScale = json_decode((string)($gradeSettingsRow['gpa_scale'] ?? ''), true);
        $layouts = $GLOBALS['auth_user_row'] ?? null;
        if (!is_array($layouts) || !array_key_exists('username', $layouts)) {
            $layout = $pdo->prepare('SELECT username, (password_hash IS NOT NULL) AS has_password, day_layout, plan_layout, day_module_order, plan_module_order, day_module_layouts, plan_module_layouts, week_starts_on,
                                            external_api_enabled, (external_api_key_hash IS NOT NULL) AS external_api_configured,
                                            text_encryption_state, text_encryption_salt, text_encryption_check
                                     FROM users WHERE id = ?');
            $layout->execute([$uid]);
            $layouts = $layout->fetch() ?: ['day_layout' => 'modules', 'plan_layout' => 'modules', 'day_module_order' => null, 'plan_module_order' => null, 'day_module_layouts' => null, 'plan_module_layouts' => null];
        }
        json_out(['rules' => $rules, 'categories' => all_categories(), 'goal_types' => $goal_types, 'day_layout' => $layouts['day_layout'], 'plan_layout' => $layouts['plan_layout'], 'day_module_order' => json_decode((string)($layouts['day_module_order'] ?? '[]'), true) ?: [], 'plan_module_order' => json_decode((string)($layouts['plan_module_order'] ?? '[]'), true) ?: [], 'day_module_layouts' => user_module_layouts($uid, 'day'), 'plan_module_layouts' => user_module_layouts($uid, 'plan'), 'week_starts_on' => (int)$layouts['week_starts_on'], 'external_api_enabled' => (bool)$layouts['external_api_enabled'], 'external_api_configured' => (bool)$layouts['external_api_configured'], 'username' => (string)$layouts['username'], 'has_password' => (bool)$layouts['has_password'], 'custom_modules' => custom_modules_config($uid), 'text_encryption_state' => (int)$layouts['text_encryption_state'], 'text_encryption_salt' => $layouts['text_encryption_salt'], 'text_encryption_check' => $layouts['text_encryption_check'], 'text_encryption_iterations' => 600000, 'lms' => lms_settings_payload($uid), 'grades' => ['enabled' => (bool)($gradeSettingsRow['enabled'] ?? false), 'canvas_url' => (string)($gradeSettingsRow['canvas_base_url'] ?? ''), 'token_configured' => (bool)($gradeSettingsRow['token_configured'] ?? false), 'gpa_scale' => is_array($gradeScale) ? $gradeScale : null]]);
    }

    if ($view === 'encryption_dump') {
        $items = [];
        $q = $pdo->prepare("SELECT id, notes AS value FROM tasks WHERE user_id = ? AND notes IS NOT NULL AND notes <> ''");
        $q->execute([$uid]);
        foreach ($q->fetchAll() as $r) $items[] = ['table' => 'tasks', 'id' => (int)$r['id'], 'field' => 'notes', 'value' => $r['value']];
        $q = $pdo->prepare("SELECT id, description AS value FROM expenses WHERE user_id = ? AND description <> ''");
        $q->execute([$uid]);
        foreach ($q->fetchAll() as $r) $items[] = ['table' => 'expenses', 'id' => (int)$r['id'], 'field' => 'description', 'value' => $r['value']];
        $q = $pdo->prepare("SELECT item_id, entry_date, detail AS value FROM custom_module_entries WHERE user_id = ? AND detail IS NOT NULL AND detail <> ''");
        $q->execute([$uid]);
        foreach ($q->fetchAll() as $r) $items[] = ['table' => 'custom_module_entries', 'id' => (int)$r['item_id'], 'date' => $r['entry_date'], 'field' => 'detail', 'value' => $r['value']];
        $q = $pdo->prepare("SELECT id, assignment_title AS value FROM lms_assignments WHERE user_id = ? AND assignment_title <> ''");
        $q->execute([$uid]);
        foreach ($q->fetchAll() as $r) $items[] = ['table' => 'lms_assignments', 'id' => (int)$r['id'], 'field' => 'assignment_title', 'value' => $r['value']];
        json_out(['items' => $items]);
    }

    $date = need_date($_GET['date'] ?? null);
    $ws = week_start($date);
    $we = week_end($ws);

    if ($view === 'day') {
        json_out(day_view_payload($date));
    }

    if ($view === 'week') {
        $currentWeekStart = week_start(need_date($_GET['today'] ?? $date));
        $types = [];
        $tq = $pdo->prepare('SELECT goal_key AS `key`, label FROM user_goal_types WHERE user_id = ? AND active = 1 ORDER BY label');
        $tq->execute([$uid]);
        $types = $tq->fetchAll();
        if (isset($GLOBALS['auth_user_row']) && array_key_exists('plan_module_order', $GLOBALS['auth_user_row'])) {
            $planPrefs = $GLOBALS['auth_user_row'];
        } else {
            $planOrderQ = $pdo->prepare('SELECT plan_module_order, plan_module_layouts FROM users WHERE id = ?'); $planOrderQ->execute([$uid]);
            $planPrefs = $planOrderQ->fetch() ?: [];
        }
        $planOrder = json_decode((string)($planPrefs['plan_module_order'] ?? '[]'), true);
        if (!is_array($planOrder)) $planOrder = [];
        $planLayouts = user_module_layouts($uid, 'plan');

        json_out([
            'week'        => week_summary($ws),
            'current_week_start' => $currentWeekStart,
            'goals'       => week_goals($ws),
            'goal_types'  => $types,
            'lms_enabled' => lms_settings_payload($uid)['enabled'],
            'lms_assignments' => lms_assignments_for_range($ws, $we),
            'plan_module_order' => $planOrder,
            'plan_module_layouts' => $planLayouts,
            'custom_modules' => custom_list_modules_for_week($ws),
        ]);
    }

    if ($view === 'data') {
        $group = in_array(($_GET['group'] ?? 'week'), ['week', '4weeks', 'month'], true) ? (string)$_GET['group'] : 'week';
        $periods = [];
        $selectedWeekStart = week_start($date);
        if ($group === 'week') {
            $rangeStart = $selectedWeekStart;
            $rangeEnd = week_end($rangeStart);
            for ($i = 0; $i < 7; $i++) {
                $day = (new DateTimeImmutable($rangeStart))->modify("+$i days")->format('Y-m-d');
                $periods[] = ['start' => $day, 'end' => $day, 'key' => $day];
            }
            $rangeLabel = (new DateTimeImmutable($rangeStart))->format('M j') . ' – ' . (new DateTimeImmutable($rangeEnd))->format('M j');
        } elseif ($group === '4weeks') {
            $rangeEnd = week_end($selectedWeekStart);
            $rangeStart = (new DateTimeImmutable($selectedWeekStart))->modify('-21 days')->format('Y-m-d');
            for ($i = 0; $i < 4; $i++) {
                $periodStart = (new DateTimeImmutable($rangeStart))->modify('+' . ($i * 7) . ' days')->format('Y-m-d');
                $periodEnd = week_end($periodStart);
                $periods[] = ['start' => $periodStart, 'end' => $periodEnd, 'key' => $periodStart];
            }
            $rangeLabel = (new DateTimeImmutable($rangeStart))->format('M j') . ' – ' . (new DateTimeImmutable($rangeEnd))->format('M j');
        } else {
            $monthStart = (new DateTimeImmutable(substr($date, 0, 7) . '-01'))->format('Y-m-d');
            $monthEnd = (new DateTimeImmutable($monthStart))->modify('last day of this month')->format('Y-m-d');
            $cursor = new DateTimeImmutable($monthStart);
            while ($cursor->format('Y-m-d') <= $monthEnd) {
                $weekStart = week_start($cursor->format('Y-m-d'));
                $weekEnd = week_end($weekStart);
                $start = max($weekStart, $monthStart);
                $end = min($weekEnd, $monthEnd);
                $periods[] = ['start' => $start, 'end' => $end, 'key' => $weekStart];
                $cursor = (new DateTimeImmutable($weekEnd))->modify('+1 day');
            }
            $rangeStart = $monthStart;
            $rangeEnd = $monthEnd;
            $rangeLabel = (new DateTimeImmutable($monthStart))->format('F Y');
        }
        $points = array_fill_keys(array_column($periods, 'key'), 0);
        $spending = array_fill_keys(array_column($periods, 'key'), 0);
        $weeklyGoals = [];
        $firstWeek = $group === 'week' ? $selectedWeekStart : $periods[0]['key'];
        $lastWeek = $group === 'week' ? $selectedWeekStart : $periods[count($periods) - 1]['key'];
        $st = $pdo->prepare('SELECT week_start, points_goal FROM points_plans WHERE user_id = ? AND week_start BETWEEN ? AND ?');
        $st->execute([$uid, $firstWeek, $lastWeek]);
        foreach ($st->fetchAll() as $row) $weeklyGoals[(string)$row['week_start']] = $row['points_goal'] === null ? null : (int)$row['points_goal'];
        $st = $pdo->prepare('SELECT completed_on, SUM(points) AS points FROM tasks WHERE user_id = ? AND done = 1 AND completed_on BETWEEN ? AND ? GROUP BY completed_on');
        $st->execute([$uid, $rangeStart, $rangeEnd]);
        foreach ($st->fetchAll() as $row) {
            $day = (string)$row['completed_on'];
            $key = $group === 'week' ? $day : week_start($day);
            if (array_key_exists($key, $points)) $points[$key] += (int)($row['points'] ?? 0);
        }
        $st = $pdo->prepare('SELECT expense_date, SUM(amount_cents) AS amount_cents FROM expenses WHERE user_id = ? AND expense_date BETWEEN ? AND ? GROUP BY expense_date');
        $st->execute([$uid, $rangeStart, $rangeEnd]);
        foreach ($st->fetchAll() as $row) {
            $day = (string)$row['expense_date'];
            $key = $group === 'week' ? $day : week_start($day);
            if (array_key_exists($key, $spending)) $spending[$key] += (int)$row['amount_cents'];
        }
        $assignmentPoints = array_fill_keys(array_column($periods, 'key'), 0);
        $lmsSettingsQ = $pdo->prepare('SELECT enabled, combine_points FROM lms_settings WHERE user_id = ?'); $lmsSettingsQ->execute([$uid]);
        $lmsSettingsRow = $lmsSettingsQ->fetch() ?: ['enabled' => 0, 'combine_points' => 0];
        $lmsEnabled = (bool)$lmsSettingsRow['enabled'];
        $lmsCombinePoints = $lmsEnabled && (bool)$lmsSettingsRow['combine_points'];
        if ($lmsEnabled) {
            if ($lmsCombinePoints) {
                $assignmentQ = $pdo->prepare('SELECT a.completed_on AS point_date, a.points FROM lms_assignments a JOIN lms_sources s ON s.id = a.source_id AND s.user_id = a.user_id WHERE a.user_id = ? AND s.active = 1 AND a.active = 1 AND a.dismissed = 0 AND a.completed = 1 AND a.points IS NOT NULL AND a.completed_on BETWEEN ? AND ?');
            } else {
                $assignmentQ = $pdo->prepare('SELECT a.due_date AS point_date, a.points FROM lms_assignments a JOIN lms_sources s ON s.id = a.source_id AND s.user_id = a.user_id WHERE a.user_id = ? AND s.active = 1 AND a.active = 1 AND a.dismissed = 0 AND a.points IS NOT NULL AND a.due_date BETWEEN ? AND ?');
            }
            $assignmentQ->execute([$uid, $rangeStart, $rangeEnd]);
            foreach ($assignmentQ->fetchAll() as $row) {
                $day = (string)$row['point_date'];
                $key = $group === 'week' ? $day : week_start($day);
                if (!array_key_exists($key, $assignmentPoints)) continue;
                if ($lmsCombinePoints) $points[$key] += (int)$row['points'];
                else $assignmentPoints[$key] += (int)$row['points'];
            }
        }

        $pointsSeries = [];
        $assignmentPointsSeries = [];
        $spendingSeries = [];
        foreach ($periods as $period) {
            $periodStart = new DateTimeImmutable($period['start']);
            $periodEnd = new DateTimeImmutable($period['end']);
            $label = $group === 'week'
                ? $periodStart->format('D, M j')
                : ($periodStart->format('M') === $periodEnd->format('M')
                    ? $periodStart->format('M j') . '–' . $periodEnd->format('j')
                    : $periodStart->format('M j') . '–' . $periodEnd->format('M j'));
            $axisLabel = $group === 'week'
                ? (new DateTimeImmutable($period['start']))->format('D')
                : (new DateTimeImmutable($period['start']))->format('M j');
            $pointsSeries[] = ['start' => $period['start'], 'label' => $label, 'axis_label' => $axisLabel, 'value' => $points[$period['key']],
                'goal' => $group !== 'week' ? ($weeklyGoals[$period['key']] ?? null) : null];
            $assignmentPointsSeries[] = ['start' => $period['start'], 'label' => $label, 'axis_label' => $axisLabel, 'value' => $assignmentPoints[$period['key']]];
            $spendingSeries[] = ['start' => $period['start'], 'label' => $label, 'axis_label' => $axisLabel, 'value' => $spending[$period['key']]];
        }

        $weeklyBudgetQ = $pdo->prepare('SELECT week_start, budget_cents FROM weeks WHERE user_id = ? AND week_start BETWEEN ? AND ?');
        $weeklyBudgetQ->execute([$uid, $firstWeek, $lastWeek]);
        $weeklyBudgets = [];
        foreach ($weeklyBudgetQ->fetchAll() as $row) $weeklyBudgets[(string)$row['week_start']] = $row['budget_cents'] === null ? null : (int)$row['budget_cents'];
        $budgetTotal = 0;
        $pointsGoalTotal = 0;
        $budgetPlanned = false;
        $pointsPlanned = false;
        $plannedWeekKeys = $group === 'week' ? [$selectedWeekStart] : array_column($periods, 'key');
        foreach ($plannedWeekKeys as $weekKey) {
            $overlapStart = max($rangeStart, $weekKey);
            $overlapEnd = min($rangeEnd, week_end($weekKey));
            $overlapDays = (int)(new DateTimeImmutable($overlapStart))->diff(new DateTimeImmutable($overlapEnd))->days + 1;
            $factor = $overlapDays / 7;
            if (array_key_exists($weekKey, $weeklyBudgets) && $weeklyBudgets[$weekKey] !== null) {
                $budgetTotal += (int)round($weeklyBudgets[$weekKey] * $factor);
                $budgetPlanned = true;
            }
            if (array_key_exists($weekKey, $weeklyGoals) && $weeklyGoals[$weekKey] !== null) {
                $pointsGoalTotal += (int)round($weeklyGoals[$weekKey] * $factor);
                $pointsPlanned = true;
            }
        }

        $st = $pdo->prepare('SELECT COALESCE(c.name, \'Uncategorized\') AS category,
                                    SUM(CASE WHEN e.amount_cents > 0 THEN e.amount_cents ELSE 0 END) AS cents,
                                    SUM(CASE WHEN e.amount_cents < 0 THEN -e.amount_cents ELSE 0 END) AS refunds_cents,
                                    SUM(e.amount_cents) AS net_cents
                             FROM expenses e LEFT JOIN categories c ON c.id = e.category_id AND c.user_id = e.user_id
                             WHERE e.user_id = ? AND e.expense_date BETWEEN ? AND ?
                             GROUP BY c.id, c.name ORDER BY cents DESC, refunds_cents DESC');
        $st->execute([$uid, $rangeStart, $rangeEnd]);
        $by = $st->fetchAll();
        foreach ($by as &$b) {
            $b['cents'] = (int)$b['cents'];
            $b['refunds_cents'] = (int)$b['refunds_cents'];
            $b['net_cents'] = (int)$b['net_cents'];
        }
        $goalPlanQ = $pdo->prepare('SELECT p.id, p.week_start, p.target_count, COALESCE(t.label, p.category_key) AS category
                                    FROM goal_plans p LEFT JOIN user_goal_types t ON t.user_id = p.user_id AND t.goal_key = p.category_key
                                    WHERE p.user_id = ? AND p.active = 1
                                      AND p.week_start BETWEEN DATE_SUB(?, INTERVAL 6 DAY) AND ?
                                    ORDER BY t.label, p.week_start, p.title');
        $goalPlanQ->execute([$uid, $rangeStart, $rangeEnd]);
        $goalPlans = $goalPlanQ->fetchAll();
        $goalCheckQ = $pdo->prepare('SELECT goal_id, check_date FROM goal_plan_checks WHERE user_id = ? AND check_date BETWEEN ? AND ? ORDER BY check_date');
        $goalCheckQ->execute([$uid, $rangeStart, $rangeEnd]);
        $goalChecks = [];
        foreach ($goalCheckQ->fetchAll() as $check) $goalChecks[(int)$check['goal_id']][] = (string)$check['check_date'];
        $goalProgress = [];
        foreach ($goalPlans as $goal) {
            $goalStart = (string)$goal['week_start'];
            $goalEnd = week_end($goalStart);
            $overlapStart = max($rangeStart, $goalStart);
            $overlapEnd = min($rangeEnd, $goalEnd);
            $overlapDays = (int)(new DateTimeImmutable($overlapStart))->diff(new DateTimeImmutable($overlapEnd))->days + 1;
            $targetCount = (int)$goal['target_count'];
            $planned = $targetCount === 1 ? 1 : (int)ceil($targetCount * $overlapDays / 7);
            $dates = array_values(array_filter($goalChecks[(int)$goal['id']] ?? [],
                static fn(string $day): bool => $day >= $overlapStart && $day <= $overlapEnd));
            $completed = min($planned, count(array_unique($dates)));
            $category = (string)$goal['category'];
            $goalProgress[$category] ??= ['category' => $category, 'planned' => 0, 'completed' => 0];
            $goalProgress[$category]['planned'] += $planned;
            $goalProgress[$category]['completed'] += $completed;
        }
        $goalProgress = array_values($goalProgress);
        // Custom modules: check-ins per input, a check-in series for charting, and the written details.
        $todayStr = need_date($_GET['today'] ?? date('Y-m-d'));
        $elapsedEnd = min($rangeEnd, $todayStr);
        $daysInPeriod = $elapsedEnd < $rangeStart ? 0 : (int)(new DateTimeImmutable($rangeStart))->diff(new DateTimeImmutable($elapsedEnd))->days + 1;
        $periodLabels = function (array $period) use ($group): array {
            $start = new DateTimeImmutable($period['start']);
            $end = new DateTimeImmutable($period['end']);
            $label = $group === 'week' ? $start->format('D, M j')
                : ($start->format('M') === $end->format('M')
                    ? $start->format('M j') . '–' . $end->format('j')
                    : $start->format('M j') . '–' . $end->format('M j'));
            $axis = $group === 'week' ? $start->format('D') : $start->format('M j');
            return [$label, $axis];
        };
        $cq = $pdo->prepare("SELECT m.id AS module_id, m.name, m.active AS module_active, i.id AS item_id, i.label, i.ask_detail, i.active AS item_active,
                                    e.entry_date, e.points, e.detail
                             FROM custom_module_items i
                             JOIN custom_modules m ON m.user_id = i.user_id AND m.id = i.module_id
                             LEFT JOIN custom_module_entries e ON e.user_id = i.user_id AND e.item_id = i.id AND e.entry_date BETWEEN ? AND ?
                             WHERE i.user_id = ? AND m.module_type <> 'shopping_list' AND ((i.active = 1 AND m.active = 1) OR e.item_id IS NOT NULL)
                             ORDER BY m.sort_order, m.id, i.sort_order, i.id, e.entry_date");
        $cq->execute([$rangeStart, $rangeEnd, $uid]);
        $customModules = [];
        foreach ($cq->fetchAll() as $row) {
            $mid = (int)$row['module_id'];
            if (!isset($customModules[$mid])) {
                $customModules[$mid] = ['id' => $mid, 'name' => (string)$row['name'], 'removed' => !(int)$row['module_active'],
                    'total_checks' => 0, 'total_points' => 0, 'days_in_period' => $daysInPeriod, 'items' => [], 'details' => [],
                    '_count' => array_fill_keys(array_column($periods, 'key'), 0), '_points' => array_fill_keys(array_column($periods, 'key'), 0)];
            }
            $iid = (int)$row['item_id'];
            if (!isset($customModules[$mid]['items'][$iid])) {
                $customModules[$mid]['items'][$iid] = ['id' => $iid, 'label' => (string)$row['label'], 'ask_detail' => (bool)$row['ask_detail'],
                    'removed' => !(int)$row['item_active'], 'days_checked' => 0, 'points_earned' => 0];
            }
            if ($row['entry_date'] === null) continue;
            $day = (string)$row['entry_date'];
            $key = $group === 'week' ? $day : week_start($day);
            $pts = (int)$row['points'];
            $customModules[$mid]['items'][$iid]['days_checked']++;
            $customModules[$mid]['items'][$iid]['points_earned'] += $pts;
            $customModules[$mid]['total_checks']++;
            $customModules[$mid]['total_points'] += $pts;
            if (array_key_exists($key, $customModules[$mid]['_count'])) {
                $customModules[$mid]['_count'][$key]++;
                $customModules[$mid]['_points'][$key] += $pts;
            }
            if ($row['detail'] !== null && $row['detail'] !== '') {
                $customModules[$mid]['details'][] = ['date' => $day, 'item' => (string)$row['label'], 'detail' => (string)$row['detail']];
            }
        }
        $customOut = [];
        foreach ($customModules as $cm) {
            $series = [];
            foreach ($periods as $period) {
                [$label, $axisLabel] = $periodLabels($period);
                $series[] = ['start' => $period['start'], 'label' => $label, 'axis_label' => $axisLabel,
                    'value' => $cm['_count'][$period['key']], 'points' => $cm['_points'][$period['key']]];
            }
            usort($cm['details'], static fn(array $x, array $y): int => strcmp($y['date'], $x['date']));
            $cm['details'] = array_slice($cm['details'], 0, 100);
            $cm['items'] = array_values($cm['items']);
            $cm['series'] = $series;
            unset($cm['_count'], $cm['_points']);
            $customOut[] = $cm;
        }
        json_out(['range_start' => $rangeStart, 'range_end' => $rangeEnd, 'range_label' => $rangeLabel,
            'selected_week_start' => $selectedWeekStart, 'current_week_start' => week_start(need_date($_GET['today'] ?? date('Y-m-d'))),
            'by_category' => $by, 'goal_progress' => $goalProgress, 'points_group' => $group, 'points_chart' => $pointsSeries,
            'assignment_points_chart' => $assignmentPointsSeries, 'lms_enabled' => $lmsEnabled, 'lms_combine_points' => $lmsCombinePoints, 'spending_chart' => $spendingSeries, 'period_points' => array_sum($points), 'period_spending_cents' => array_sum($spending),
            'period_points_goal' => $pointsPlanned ? $pointsGoalTotal : null, 'period_budget_cents' => $budgetPlanned ? $budgetTotal : null,
            'custom_modules' => $customOut]);
    }

    json_out(['error' => 'unknown view'], 400);
}

function goal_target_count(array $in): int {
    if (array_key_exists('target_count', $in)) {
        $count = filter_var($in['target_count'], FILTER_VALIDATE_INT);
        if ($count === false || $count < 1 || $count > 7) json_out(['error' => 'Goal frequency must be 1–7 times per week'], 400);
        return $count;
    }
    return !empty($in['repeats_daily']) ? 7 : 1;
}

function handle_action(array $in): never {
    $pdo = db();
    $uid = auth_user_id();
    $id = (int)($in['id'] ?? 0);

    switch ($in['action'] ?? '') {

    // ---- Tasks ----
    case 'lms_fetch': {
        $from = need_date($in['date_from'] ?? null); $to = need_date($in['date_to'] ?? null);
        if ($to < $from || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 6) json_out(['error' => 'Choose a date range of up to seven days'], 400);
        $sourceId = filter_var($in['source_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$sourceId || $sourceId < 1) json_out(['error' => 'invalid source'], 400);
        $cooldown = $pdo->prepare('UPDATE lms_sources SET last_fetched_at = NOW() WHERE id = ? AND user_id = ? AND active = 1 AND (last_fetched_at IS NULL OR last_fetched_at < DATE_SUB(NOW(), INTERVAL 20 SECOND))');
        $cooldown->execute([$sourceId, $uid]);
        if ($cooldown->rowCount() !== 1) {
            $exists = $pdo->prepare('SELECT 1 FROM lms_sources WHERE id = ? AND user_id = ? AND active = 1'); $exists->execute([$sourceId, $uid]);
            if (!$exists->fetchColumn()) json_out(['error' => 'LMS source not found'], 404);
            json_out(['error' => 'Please wait a few seconds before updating this feed again'], 429);
        }
        $q = $pdo->prepare('SELECT feed_url FROM lms_sources WHERE id = ? AND user_id = ? AND active = 1'); $q->execute([$sourceId, $uid]);
        $feed = $q->fetchColumn(); if (!is_string($feed)) json_out(['error' => 'LMS source not found'], 404);
        $cfg = lms_settings_payload($uid);
        if (!$cfg['enabled']) json_out(['error' => 'Enable LMS assignments in Settings first'], 403);
        $sourceEnd = (new DateTimeImmutable($to))->modify('+' . $cfg['due_date_offset_days'] . ' days')->format('Y-m-d');
        $timezone = (string)($in['timezone'] ?? 'UTC');
        if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) $timezone = 'UTC';
        try {
            $ics = lms_fetch_ics($feed);
            $events = lms_parse_ics($ics, $from, $sourceEnd, $timezone);
        } catch (RuntimeException $e) {
            error_log('LMS feed fetch or parse failed for user ' . $uid . ', source ' . (int)$sourceId . ': ' . $e->getMessage());
            json_out(['error' => $e->getMessage()], 502);
        }
        $out = [];
        foreach ($events as $event) {
            $sourceDueDate = $event['due_date'];
            $dueDate = (new DateTimeImmutable($sourceDueDate))->modify('-' . $cfg['due_date_offset_days'] . ' days')->format('Y-m-d');
            if ($dueDate < $from || $dueDate > $to) continue;
            $excluded = false; foreach ($cfg['exclude_rules'] as $r) if (mb_stripos($event['title'], $r['pattern']) !== false) { $excluded = true; break; }
            if ($excluded) continue;
            $points = match_points($event['title'], $cfg['point_rules']); $source = $points === null ? 'none' : 'lms_rule';
            if ($points === null && $cfg['use_task_point_rules']) { $points = match_points($event['title'], $cfg['task_rules']); if ($points !== null) $source = 'task_rule'; }
            $out[] = ['external_uid' => $event['external_uid'], 'title' => $event['title'], 'source_due_date' => $sourceDueDate, 'due_date' => $dueDate, 'points' => $points, 'points_source' => $source];
        }
        $encState = (int)($GLOBALS['auth_user_row']['text_encryption_state'] ?? 0);
        if ($encState === 0) {
            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE lms_assignments SET active = 0 WHERE user_id = ? AND source_id = ? AND due_date BETWEEN ? AND ? AND due_date_override IS NULL')->execute([$uid, $sourceId, $from, $to]);
                $seen = [];
                $placeholders = [];
                $params = [];
                foreach ($out as $item) {
                    $uidExternal = trim((string)$item['external_uid']);
                    if ($uidExternal === '' || isset($seen[$uidExternal])) continue;
                    $seen[$uidExternal] = true;
                    $placeholders[] = '(?,?,?,?,?,?,?,?,1)';
                    array_push($params, $uid, $sourceId, $uidExternal, trim((string)$item['title']), $item['due_date'], $item['source_due_date'], $item['points'], $item['points_source']);
                }
                if ($placeholders) {
                    $sql = "INSERT INTO lms_assignments (user_id, source_id, external_uid, assignment_title, due_date, source_due_date, points, points_source, active) VALUES "
                         . implode(',', $placeholders)
                         . " ON DUPLICATE KEY UPDATE assignment_title = VALUES(assignment_title), source_due_date = VALUES(source_due_date), due_date = IF(due_date_override IS NOT NULL, due_date_override, VALUES(due_date)), points = VALUES(points), points_source = VALUES(points_source), active = IF(dismissed = 1, 0, 1)";
                    $pdo->prepare($sql)->execute($params);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            json_out(['source_id' => (int)$sourceId, 'assignments' => $out, 'applied' => true, 'synced' => count($seen)]);
        }
        json_out(['source_id' => (int)$sourceId, 'assignments' => $out, 'applied' => false]);
    }
    case 'lms_settings_save': {
        $enabled = filter_var($in['enabled'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $taskRules = filter_var($in['use_task_point_rules'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $combinePoints = filter_var($in['combine_points'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null || $taskRules === null || $combinePoints === null) json_out(['error' => 'invalid LMS setting'], 400);
        $pdo->prepare('INSERT INTO lms_settings (user_id, enabled, use_task_point_rules, combine_points) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), use_task_point_rules = VALUES(use_task_point_rules), combine_points = VALUES(combine_points)')->execute([$uid, $enabled ? 1 : 0, $taskRules ? 1 : 0, $combinePoints ? 1 : 0]);
        json_out(['ok' => true]);
    }
    case 'lms_points_save': {
        $ws = week_start(need_date($in['date'] ?? null));
        $points = clean_points($in['points_goal'] ?? null, 1000);
        $pdo->prepare('INSERT INTO points_plans (user_id, week_start, lms_points_goal) VALUES (?,?,?) ON DUPLICATE KEY UPDATE lms_points_goal = VALUES(lms_points_goal)')
            ->execute([$uid, $ws, $points]);
        json_out(['ok' => true]);
    }
    case 'lms_due_date_offset_save': {
        $days = filter_var($in['days'] ?? null, FILTER_VALIDATE_INT);
        if ($days === false || $days < 0 || $days > 30) json_out(['error' => 'Choose a due date adjustment from 0 to 30 days'], 400);
        $pdo->prepare('INSERT INTO lms_settings (user_id, due_date_offset_days) VALUES (?,?) ON DUPLICATE KEY UPDATE due_date_offset_days = VALUES(due_date_offset_days)')
            ->execute([$uid, $days]);
        $pdo->exec('UPDATE lms_assignments SET due_date = COALESCE(due_date_override, DATE_SUB(source_due_date, INTERVAL ' . (int)$days . ' DAY)) WHERE user_id = ' . (int)$uid . ' AND dismissed = 0 AND source_due_date IS NOT NULL');
        json_out(['ok' => true]);
    }
    case 'lms_source_add': {
        $label = trim((string)($in['label'] ?? '')); $url = trim((string)($in['feed_url'] ?? ''));
        if ($label === '' || mb_strlen($label) > 100 || lms_allowed_host($url) === null || strlen($url) > 3000) json_out(['error' => 'Enter a label and an HTTPS ICS URL from BYU Learning Suite or BYU Canvas'], 400);
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM lms_sources WHERE user_id = ? AND active = 1'); $cnt->execute([$uid]);
        if ((int)$cnt->fetchColumn() >= 20) json_out(['error' => 'You can add up to 20 LMS feeds'], 400);
        $pdo->prepare('INSERT INTO lms_sources (user_id, label, feed_url) VALUES (?,?,?)')->execute([$uid, $label, $url]);
        json_out(['ok' => true]);
    }
    case 'lms_source_delete': {
        need_id($id); $pdo->prepare('DELETE FROM lms_sources WHERE id = ? AND user_id = ?')->execute([$id, $uid]); json_out(['ok' => true]);
    }
    case 'lms_rule_add': {
        $type = (string)($in['rule_type'] ?? ''); $pattern = trim((string)($in['pattern'] ?? ''));
        if (!in_array($type, ['exclude','points'], true) || $pattern === '' || mb_strlen($pattern) > 100) json_out(['error' => 'Enter a rule phrase up to 100 characters'], 400);
        $points = $type === 'points' ? clean_points($in['points'] ?? null, 1000) : null;
        if ($type === 'points' && $points === null) json_out(['error' => 'Enter a point value'], 400);
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM lms_rules WHERE user_id = ? AND rule_type = ?'); $cnt->execute([$uid, $type]);
        if ((int)$cnt->fetchColumn() >= 50) json_out(['error' => 'You can add up to 50 rules of each type'], 400);
        $pdo->prepare('INSERT INTO lms_rules (user_id, rule_type, pattern, points) VALUES (?,?,?,?)')->execute([$uid, $type, $pattern, $points]); json_out(['ok' => true]);
    }
    case 'lms_rule_delete': {
        need_id($id); $pdo->prepare('DELETE FROM lms_rules WHERE id = ? AND user_id = ?')->execute([$id, $uid]); json_out(['ok' => true]);
    }
    case 'lms_sync_apply': {
        $sourceId = (int)($in['source_id'] ?? 0); need_id($sourceId);
        $from = need_date($in['date_from'] ?? null); $to = need_date($in['date_to'] ?? null);
        if ($to < $from || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 6) json_out(['error' => 'Choose a date range of up to seven days'], 400);
        $own = $pdo->prepare('SELECT id FROM lms_sources WHERE id = ? AND user_id = ? AND active = 1'); $own->execute([$sourceId, $uid]); if (!$own->fetchColumn()) json_out(['error' => 'LMS source not found'], 404);
        $dateOffsetDays = lms_settings_payload($uid)['due_date_offset_days'];
        $sourceEnd = (new DateTimeImmutable($to))->modify('+' . $dateOffsetDays . ' days')->format('Y-m-d');
        $items = $in['assignments'] ?? null; if (!is_array($items) || count($items) > 500) json_out(['error' => 'Invalid LMS assignment batch'], 400);
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE lms_assignments SET active = 0 WHERE user_id = ? AND source_id = ? AND due_date BETWEEN ? AND ? AND due_date_override IS NULL')->execute([$uid, $sourceId, $from, $to]);
            $seen = [];
            $placeholders = [];
            $params = [];
            foreach ($items as $item) {
                if (!is_array($item)) json_out(['error' => 'Invalid LMS assignment'], 400);
                $uidExternal = trim((string)($item['external_uid'] ?? '')); $title = trim((string)($item['assignment_title'] ?? ''));
                $sourceDay = need_date($item['source_due_date'] ?? null);
                $day = need_date($item['due_date'] ?? null);
                $calculatedDay = (new DateTimeImmutable($sourceDay))->modify('-' . $dateOffsetDays . ' days')->format('Y-m-d');
                $pts = clean_points($item['points'] ?? null, 1000);
                $pointSource = (string)($item['points_source'] ?? 'none');
                if ($uidExternal === '' || strlen($uidExternal) > 512 || $title === '' || strlen($title) > 40000 || ($title !== '' && !is_encrypted_text($title) && mb_strlen($title) > 1000) || $sourceDay < $from || $sourceDay > $sourceEnd || $day !== $calculatedDay || $day < $from || $day > $to || !in_array($pointSource, ['lms_rule','task_rule','none'], true)) json_out(['error' => 'Invalid LMS assignment fields'], 400);
                if (isset($seen[$uidExternal])) continue; $seen[$uidExternal] = true;
                $placeholders[] = '(?,?,?,?,?,?,?,?,1)';
                array_push($params, $uid, $sourceId, $uidExternal, $title, $day, $sourceDay, $pts, $pointSource);
            }
            if ($placeholders) {
                $sql = "INSERT INTO lms_assignments (user_id, source_id, external_uid, assignment_title, due_date, source_due_date, points, points_source, active) VALUES "
                     . implode(',', $placeholders)
                     . " ON DUPLICATE KEY UPDATE assignment_title = VALUES(assignment_title), source_due_date = VALUES(source_due_date), due_date = IF(due_date_override IS NOT NULL, due_date_override, VALUES(due_date)), points = VALUES(points), points_source = VALUES(points_source), active = IF(dismissed = 1, 0, 1)";
                $pdo->prepare($sql)->execute($params);
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        json_out(['ok' => true, 'synced' => count($seen)]);
    }
    case 'lms_assignment_toggle': {
        need_id($id); $done = !empty($in['completed']) ? 1 : 0;
        $completedOn = $done ? need_date($in['date'] ?? null) : null;
        $pdo->prepare('UPDATE lms_assignments SET completed = ?, completed_on = ? WHERE id = ? AND user_id = ? AND active = 1')->execute([$done, $completedOn, $id, $uid]); json_out(['ok' => true]);
    }
    case 'lms_assignment_due_date': {
        need_id($id);
        $current = $pdo->prepare('SELECT source_due_date FROM lms_assignments WHERE id = ? AND user_id = ? AND active = 1');
        $current->execute([$id, $uid]);
        $sourceDueDate = $current->fetchColumn();
        if (!is_string($sourceDueDate)) json_out(['error' => 'LMS assignment not found'], 404);
        $offset = lms_settings_payload($uid)['due_date_offset_days'];
        if (!array_key_exists('due_date', $in) || $in['due_date'] === null || $in['due_date'] === '') {
            $dueDate = (new DateTimeImmutable($sourceDueDate))->modify('-' . $offset . ' days')->format('Y-m-d');
            $override = null;
        } else {
            $dueDate = need_date($in['due_date']);
            $override = $dueDate;
        }
        $pdo->prepare('UPDATE lms_assignments SET due_date = ?, due_date_override = ? WHERE id = ? AND user_id = ? AND active = 1')->execute([$dueDate, $override, $id, $uid]);
        json_out(['ok' => true]);
    }
    case 'lms_assignment_delete': {
        need_id($id);
        $pdo->prepare('UPDATE lms_assignments SET active = 0, dismissed = 1 WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        json_out(['ok' => true]);
    }

    // ---- Tasks ----
    case 'task_create': {
        $title = clean_title($in['title'] ?? '');
        [$pts, $src] = resolve_points($title, $in['points'] ?? null);
        $date = need_date($in['date'] ?? null);
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE tasks SET sort_order = sort_order + 1 WHERE user_id = ? AND task_date = ?')
                ->execute([$uid, $date]);
            $pdo->prepare('INSERT INTO tasks (user_id, title, notes, task_date, points, points_source, sort_order) VALUES (?,?,?,?,?,?,?)')
                ->execute([$uid, $title, clean_notes($in['notes'] ?? ''), $date, $pts, $src, 0]);
            $newId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        json_out(['ok' => true, 'id' => $newId, 'points' => $pts]);
    }
    case 'task_reorder': {
        $date = need_date($in['date'] ?? null);
        $rawIds = $in['ids'] ?? null;
        if (!is_array($rawIds) || count($rawIds) > 500) json_out(['error' => 'invalid task order'], 400);
        $ids = [];
        foreach ($rawIds as $rawId) {
            if ((!is_int($rawId) && !(is_string($rawId) && ctype_digit($rawId))) || (int)$rawId < 1) {
                json_out(['error' => 'invalid task order'], 400);
            }
            $ids[] = (int)$rawId;
        }
        if (count(array_unique($ids)) !== count($ids)) json_out(['error' => 'invalid task order'], 400);

        $pdo->beginTransaction();
        try {
            $current = $pdo->prepare('SELECT id FROM tasks WHERE user_id = ? AND task_date = ? AND done = 0 FOR UPDATE');
            $current->execute([$uid, $date]);
            $expectedIds = array_map('intval', $current->fetchAll(PDO::FETCH_COLUMN));
            $sortedIds = $ids;
            sort($sortedIds, SORT_NUMERIC);
            sort($expectedIds, SORT_NUMERIC);
            if ($sortedIds !== $expectedIds) {
                $pdo->rollBack();
                json_out(['error' => 'tasks changed; reload and try again'], 409);
            }
            if ($ids) {
                $case = 'CASE id'; $caseParams = [];
                foreach ($ids as $position => $taskId) { $case .= ' WHEN ? THEN ?'; $caseParams[] = $taskId; $caseParams[] = $position + 1; }
                $in = implode(',', array_fill(0, count($ids), '?'));
                $sql = 'UPDATE tasks SET sort_order = ' . $case . ' END WHERE user_id = ? AND task_date = ? AND done = 0 AND id IN (' . $in . ')';
                $pdo->prepare($sql)->execute([...$caseParams, $uid, $date, ...$ids]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        json_out(['ok' => true]);
    }
    case 'task_update': {
        need_id($id);
        $title = clean_title($in['title'] ?? '');
        [$pts, $src] = resolve_points($title, $in['points'] ?? null);
        $moveTo = isset($in['task_date']) ? need_date($in['task_date']) : null;
        if ($moveTo !== null) {
            $pdo->beginTransaction();
            try {
                $current = $pdo->prepare('SELECT task_date FROM tasks WHERE id = ? AND user_id = ? FOR UPDATE');
                $current->execute([$id, $uid]);
                $currentDate = $current->fetchColumn();
                $newOrder = null;
                if ($currentDate !== false && $currentDate !== $moveTo) {
                    $pdo->prepare('UPDATE tasks SET sort_order = sort_order + 1 WHERE user_id = ? AND task_date = ? AND done = 0 AND id <> ?')
                        ->execute([$uid, $moveTo, $id]);
                    $newOrder = 0;
                }
                $pdo->prepare('UPDATE tasks SET title = ?, notes = ?, points = ?, points_source = ?,
                               task_date = COALESCE(?, task_date), sort_order = COALESCE(?, sort_order) WHERE id = ? AND user_id = ?')
                    ->execute([$title, clean_notes($in['notes'] ?? ''), $pts, $src, $moveTo, $newOrder, $id, $uid]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        } else {
            $pdo->prepare('UPDATE tasks SET title = ?, notes = ?, points = ?, points_source = ? WHERE id = ? AND user_id = ?')
                ->execute([$title, clean_notes($in['notes'] ?? ''), $pts, $src, $id, $uid]);
        }
        json_out(['ok' => true, 'points' => $pts]);
    }
    case 'task_toggle': {
        need_id($id);
        $done = !empty($in['done']);
        $on = $done ? need_date($in['date'] ?? null) : null;
        // Checking a task off also moves it to the day it was completed, so a carried-over
        // task no longer counts toward today's points while still sitting on an older day.
        // Unchecking leaves task_date alone.
        $pdo->prepare('UPDATE tasks SET done = ?, completed_on = ?, task_date = COALESCE(?, task_date) WHERE id = ? AND user_id = ?')
            ->execute([$done ? 1 : 0, $on, $on, $id, $uid]);
        json_out(['ok' => true]);
    }
    case 'task_delete': {
        need_id($id);
        $pdo->prepare('DELETE FROM tasks WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        json_out(['ok' => true]);
    }

    // ---- Weekly budget and separate points plan ----
    case 'week_save': {
        $ws = week_start(need_date($in['date'] ?? null));
        $pdo->prepare('INSERT INTO weeks (user_id, week_start, budget_cents) VALUES (?,?,?)
                       ON DUPLICATE KEY UPDATE budget_cents = VALUES(budget_cents)')
            ->execute([$uid, $ws, cents($in['budget'] ?? null, true)]);
        json_out(['ok' => true]);
    }
    case 'points_save': {
        $ws = week_start(need_date($in['date'] ?? null));
        $points = clean_points($in['points_goal'] ?? null, 1000);
        $pdo->prepare('INSERT INTO points_plans (user_id, week_start, points_goal) VALUES (?,?,?)
                       ON DUPLICATE KEY UPDATE points_goal = VALUES(points_goal)')
            ->execute([$uid, $ws, $points]);
        json_out(['ok' => true]);
    }
    case 'day_layout_save': {
        $layout = (string)($in['layout'] ?? '');
        if (!in_array($layout, ['modules', 'list'], true)) json_out(['error' => 'invalid day layout'], 400);
        $pdo->prepare('UPDATE users SET day_layout = ? WHERE id = ?')->execute([$layout, $uid]);
        json_out(['ok' => true]);
    }
    case 'plan_layout_save': {
        $layout = (string)($in['layout'] ?? '');
        if (!in_array($layout, ['modules', 'list'], true)) json_out(['error' => 'invalid Plan layout'], 400);
        $pdo->prepare('UPDATE users SET plan_layout = ? WHERE id = ?')->execute([$layout, $uid]);
        json_out(['ok' => true]);
    }
    case 'module_order_save': {
        $tab = (string)($in['tab'] ?? '');
        $order = $in['order'] ?? null;
        if (!in_array($tab, ['day', 'plan'], true) || !is_array($order) || count($order) > 50) json_out(['error' => 'invalid module order'], 400);
        $allowed = $tab === 'day' ? ['tasks', 'budget', 'goals', 'assignments'] : ['points', 'budget', 'goals', 'assignments'];
        if ($tab === 'day') {
            $custom = $pdo->prepare('SELECT id FROM custom_modules WHERE user_id = ? AND active = 1'); $custom->execute([$uid]);
            foreach ($custom->fetchAll(PDO::FETCH_COLUMN) as $moduleId) $allowed[] = 'cm-' . (int)$moduleId;
        } else {
            $custom = $pdo->prepare("SELECT id FROM custom_modules WHERE user_id = ? AND active = 1 AND module_type = 'simple_list'"); $custom->execute([$uid]);
            foreach ($custom->fetchAll(PDO::FETCH_COLUMN) as $moduleId) $allowed[] = 'cm-' . (int)$moduleId;
        }
        $modern = $pdo->prepare('SELECT id FROM modules WHERE user_id = ? AND active = 1');
        $modern->execute([$uid]);
        foreach ($modern->fetchAll(PDO::FETCH_COLUMN) as $moduleId) $allowed[] = 'mod-' . (int)$moduleId;
        $clean = [];
        foreach ($order as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true) || in_array($key, $clean, true)) json_out(['error' => 'invalid module order'], 400);
            $clean[] = $key;
        }
        $column = $tab === 'day' ? 'day_module_order' : 'plan_module_order';
        $pdo->prepare("UPDATE users SET {$column} = ? WHERE id = ?")->execute([json_encode($clean, JSON_THROW_ON_ERROR), $uid]);
        json_out(['ok' => true]);
    }
    case 'module_layouts_save': {
        $tab = (string)($in['tab'] ?? '');
        $layouts = $in['layouts'] ?? null;
        if (!in_array($tab, ['day', 'plan'], true) || !is_array($layouts) || count($layouts) > 60) json_out(['error' => 'invalid module layouts'], 400);
        $allowed = $tab === 'day' ? ['tasks', 'budget', 'goals', 'assignments'] : ['points', 'budget', 'goals', 'assignments'];
        $custom = $pdo->prepare('SELECT id FROM custom_modules WHERE user_id = ?' . ($tab === 'plan' ? " AND module_type = 'simple_list'" : ''));
        $custom->execute([$uid]);
        foreach ($custom->fetchAll(PDO::FETCH_COLUMN) as $moduleId) $allowed[] = 'cm-' . (int)$moduleId;
        // Layouts may be configured while a module is hidden; the preference
        // remains scoped to the owner's module and takes effect if reactivated.
        $modern = $pdo->prepare('SELECT id FROM modules WHERE user_id = ?');
        $modern->execute([$uid]);
        foreach ($modern->fetchAll(PDO::FETCH_COLUMN) as $moduleId) $allowed[] = 'mod-' . (int)$moduleId;
        $clean = [];
        foreach ($layouts as $key => $layout) {
            if (!is_string($key) || !in_array($layout, ['modules', 'list', 'default'], true)) json_out(['error' => 'invalid module layout'], 400);
            // Module deletion/deactivation can leave an old preference behind.
            // Drop stale keys instead of rejecting every later layout change.
            if (!in_array($key, $allowed, true)) continue;
            if ($layout !== 'default') $clean[$key] = $layout;
        }
        $column = $tab === 'day' ? 'day_module_layouts' : 'plan_module_layouts';
        $pdo->prepare("UPDATE users SET {$column} = ? WHERE id = ?")->execute([json_encode($clean, JSON_THROW_ON_ERROR), $uid]);
        json_out(['ok' => true]);
    }
    case 'week_starts_on_save': {
        $day = filter_var($in['day'] ?? null, FILTER_VALIDATE_INT);
        if ($day === false || $day < 0 || $day > 6) json_out(['error' => 'invalid week start day'], 400);
        $pdo->prepare('UPDATE users SET week_starts_on = ? WHERE id = ?')->execute([$day, $uid]);
        json_out(['ok' => true]);
    }
    case 'text_encryption_begin': {
        $mode = (string)($in['mode'] ?? '');
        $salt = (string)($in['salt'] ?? '');
        $check = (string)($in['check'] ?? '');
        if (!in_array($mode, ['enable', 'disable'], true)) json_out(['error' => 'invalid encryption mode'], 400);
        if ($mode === 'enable' && (!preg_match('/^[A-Za-z0-9_-]{22}$/', $salt) || !str_starts_with($check, 'sts1.'))) json_out(['error' => 'invalid encryption setup'], 400);
        $stateQ = $pdo->prepare('SELECT text_encryption_state FROM users WHERE id = ?');
        $stateQ->execute([$uid]);
        $state = (int)$stateQ->fetchColumn();
        if (($mode === 'enable' && $state !== 0) || ($mode === 'disable' && $state !== 1)) json_out(['error' => 'encryption state changed; reload settings'], 409);
        if ($mode === 'enable') {
            $pdo->prepare('UPDATE users SET text_encryption_state = 2, text_encryption_salt = ?, text_encryption_check = ? WHERE id = ?')
                ->execute([$salt, $check, $uid]);
        } else {
            $pdo->prepare('UPDATE users SET text_encryption_state = 3 WHERE id = ?')->execute([$uid]);
        }
        json_out(['ok' => true]);
    }
    case 'text_encryption_batch': {
        $updates = $in['updates'] ?? null;
        if (!is_array($updates) || count($updates) > 100) json_out(['error' => 'invalid encryption batch'], 400);
        $stateQ = $pdo->prepare('SELECT text_encryption_state FROM users WHERE id = ?');
        $stateQ->execute([$uid]);
        $state = (int)$stateQ->fetchColumn();
        if (!in_array($state, [2, 3], true)) json_out(['error' => 'no encryption migration is active'], 409);
        $pdo->beginTransaction();
        try {
            $updatesByField = [
                'lms_assignments' => $pdo->prepare('UPDATE lms_assignments SET assignment_title = ? WHERE id = ? AND user_id = ?'),
                'tasks' => $pdo->prepare('UPDATE tasks SET notes = ? WHERE id = ? AND user_id = ?'),
                'expenses' => $pdo->prepare('UPDATE expenses SET description = ? WHERE id = ? AND user_id = ?'),
                'custom_module_entries' => $pdo->prepare('UPDATE custom_module_entries SET detail = ? WHERE item_id = ? AND entry_date = ? AND user_id = ?'),
            ];
            foreach ($updates as $u) {
                if (!is_array($u) || !is_string($u['value'] ?? null) || strlen($u['value']) > 40000
                    || ($state === 2 && !is_encrypted_text($u['value']))
                    || ($state === 3 && is_encrypted_text($u['value']))) json_out(['error' => 'invalid encryption update'], 400);
                $id = (int)($u['id'] ?? 0);
                $table = (string)($u['table'] ?? '');
                if ($id < 1) json_out(['error' => 'invalid encryption update'], 400);
                if ($table === 'lms_assignments' && ($u['field'] ?? '') === 'assignment_title') {
                    $updatesByField['lms_assignments']->execute([$u['value'], $id, $uid]);
                } elseif ($table === 'tasks' && ($u['field'] ?? '') === 'notes') {
                    $updatesByField['tasks']->execute([$u['value'], $id, $uid]);
                } elseif ($table === 'expenses' && ($u['field'] ?? '') === 'description') {
                    $updatesByField['expenses']->execute([$u['value'], $id, $uid]);
                } elseif ($table === 'custom_module_entries' && ($u['field'] ?? '') === 'detail' && is_string($u['date'] ?? null)) {
                    $updatesByField['custom_module_entries']->execute([$u['value'], $id, $u['date'], $uid]);
                } else json_out(['error' => 'invalid encryption field'], 400);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        json_out(['ok' => true]);
    }
    case 'text_encryption_finish': {
        $stateQ = $pdo->prepare('SELECT text_encryption_state FROM users WHERE id = ?');
        $stateQ->execute([$uid]);
        $state = (int)$stateQ->fetchColumn();
        if ($state === 2) $pdo->prepare('UPDATE users SET text_encryption_state = 1 WHERE id = ?')->execute([$uid]);
        elseif ($state === 3) $pdo->prepare('UPDATE users SET text_encryption_state = 0, text_encryption_salt = NULL, text_encryption_check = NULL WHERE id = ?')->execute([$uid]);
        else json_out(['error' => 'no encryption migration is active'], 409);
        json_out(['ok' => true]);
    }
    case 'external_api_generate': {
        $apiKey = 'strivetostride_' . b64u_encode(random_bytes(32));
        $keyHash = hash('sha256', $apiKey);
        $pdo->prepare('UPDATE users SET external_api_key_hash = ? WHERE id = ?')->execute([$keyHash, $uid]);
        json_out(['ok' => true, 'api_key' => $apiKey]);
    }
    case 'external_api_set_enabled': {
        $enabled = filter_var($in['enabled'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null) json_out(['error' => 'invalid API enabled setting'], 400);
        if ($enabled) {
            $st = $pdo->prepare('SELECT external_api_key_hash FROM users WHERE id = ?');
            $st->execute([$uid]);
            if (!$st->fetchColumn()) json_out(['error' => 'generate an API key first'], 400);
        }
        $pdo->prepare('UPDATE users SET external_api_enabled = ? WHERE id = ?')->execute([$enabled ? 1 : 0, $uid]);
        json_out(['ok' => true]);
    }
    case 'external_api_revoke': {
        $pdo->prepare('UPDATE users SET external_api_enabled = 0, external_api_key_hash = NULL WHERE id = ?')->execute([$uid]);
        json_out(['ok' => true]);
    }
    case 'goal_add': {
        $type = (string)($in['category'] ?? '');
        $st = $pdo->prepare('SELECT id FROM user_goal_types WHERE user_id = ? AND goal_key = ? AND active = 1');
        $st->execute([$uid, $type]);
        if (!$st->fetchColumn()) json_out(['error' => 'unknown goal category'], 400);
        $title = clean_title($in['title'] ?? '');
        $targetCount = goal_target_count($in);
        $ws = week_start(need_date($in['date'] ?? null));
        $pdo->prepare('INSERT INTO goal_plans (user_id, week_start, category_key, title, repeats_daily, target_count) VALUES (?,?,?,?,?,?)')
            ->execute([$uid, $ws, $type, $title, $targetCount === 7 ? 1 : 0, $targetCount]);
        json_out(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
    }
    case 'goal_remove': {
        need_id($id);
        $pdo->prepare('DELETE FROM goal_plans WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        json_out(['ok' => true]);
    }
    case 'goal_update': {
        need_id($id);
        $title = clean_title($in['title'] ?? '');
        $category = (string)($in['category'] ?? '');
        $st = $pdo->prepare('SELECT id FROM user_goal_types WHERE user_id = ? AND goal_key = ? AND active = 1');
        $st->execute([$uid, $category]);
        if (!$st->fetchColumn()) json_out(['error' => 'unknown goal category'], 400);
        $targetCount = goal_target_count($in);
        $pdo->prepare('UPDATE goal_plans SET title = ?, category_key = ?, repeats_daily = ?, target_count = ? WHERE id = ? AND user_id = ?')
            ->execute([$title, $category, $targetCount === 7 ? 1 : 0, $targetCount, $id, $uid]);
        json_out(['ok' => true]);
    }
    case 'goal_check': {
        need_id($id);
        $date = need_date($in['date'] ?? null);
        $own = $pdo->prepare('SELECT week_start, target_count FROM goal_plans WHERE id = ? AND user_id = ? AND active = 1');
        $own->execute([$id, $uid]);
        $goal = $own->fetch();
        if (!$goal) json_out(['error' => 'goal not found'], 404);
        if (week_start($date) !== (string)$goal['week_start']) json_out(['error' => 'goal belongs to a different week'], 400);
        if ((int)$goal['target_count'] === 1) {
            $pdo->prepare('DELETE FROM goal_plan_checks WHERE user_id = ? AND goal_id = ?')->execute([$uid, $id]);
            if (!empty($in['checked'])) {
                $pdo->prepare('INSERT IGNORE INTO goal_plan_checks (user_id, goal_id, check_date) VALUES (?,?,?)')->execute([$uid, $id, $date]);
            }
        } elseif (!empty($in['checked'])) {
            $pdo->prepare('INSERT IGNORE INTO goal_plan_checks (user_id, goal_id, check_date) VALUES (?,?,?)')->execute([$uid, $id, $date]);
        } else {
            $pdo->prepare('DELETE FROM goal_plan_checks WHERE user_id = ? AND goal_id = ? AND check_date = ?')->execute([$uid, $id, $date]);
        }
        json_out(['ok' => true]);
    }
    // ---- Custom modules ----
    case 'cm_add': {
        $name = clean_cm_name($in['name'] ?? '');
        $moduleType = (string)($in['module_type'] ?? 'daily_check');
        if (!in_array($moduleType, ['daily_check', 'simple_list', 'shopping_list'], true)) json_out(['error' => 'invalid custom module type'], 400);
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM custom_modules WHERE user_id = ? AND active = 1');
        $cnt->execute([$uid]);
        if ((int)$cnt->fetchColumn() >= 25) json_out(['error' => 'Custom module limit reached (25)'], 400);
        $next = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM custom_modules WHERE user_id = ?');
        $next->execute([$uid]);
        $pdo->prepare('INSERT INTO custom_modules (user_id, name, module_type, sort_order) VALUES (?,?,?,?)')->execute([$uid, $name, $moduleType, (int)$next->fetchColumn()]);
        json_out(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
    }
    case 'cm_rename': {
        need_id($id);
        $pdo->prepare('UPDATE custom_modules SET name = ? WHERE id = ? AND user_id = ? AND active = 1')->execute([clean_cm_name($in['name'] ?? ''), $id, $uid]);
        json_out(['ok' => true]);
    }
    case 'cm_remove': {
        // Soft delete so past check-ins and their points stay in your history.
        need_id($id);
        $pdo->prepare('UPDATE custom_modules SET active = 0 WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        $pdo->prepare('UPDATE custom_module_items SET active = 0 WHERE module_id = ? AND user_id = ?')->execute([$id, $uid]);
        json_out(['ok' => true]);
    }
    case 'cm_item_add': {
        $moduleId = (int)($in['module_id'] ?? 0);
        need_id($moduleId);
        $own = $pdo->prepare("SELECT id FROM custom_modules WHERE id = ? AND user_id = ? AND active = 1 AND module_type = 'daily_check'");
        $own->execute([$moduleId, $uid]);
        if (!$own->fetchColumn()) json_out(['error' => 'daily-check module not found'], 404);
        $label = clean_title($in['label'] ?? '');
        $points = clean_points($in['points'] ?? null) ?? 0;
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM custom_module_items WHERE user_id = ? AND module_id = ? AND active = 1');
        $cnt->execute([$uid, $moduleId]);
        if ((int)$cnt->fetchColumn() >= 60) json_out(['error' => 'Input limit reached for this module (60)'], 400);
        $next = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM custom_module_items WHERE user_id = ? AND module_id = ?');
        $next->execute([$uid, $moduleId]);
        $pdo->prepare('INSERT INTO custom_module_items (user_id, module_id, label, points, ask_detail, sort_order) VALUES (?,?,?,?,?,?)')
            ->execute([$uid, $moduleId, $label, $points, empty($in['ask_detail']) ? 0 : 1, (int)$next->fetchColumn()]);
        json_out(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
    }
    case 'cm_list_item_add': {
        $moduleId = (int)($in['module_id'] ?? 0);
        need_id($moduleId);
        $own = $pdo->prepare("SELECT id FROM custom_modules WHERE id = ? AND user_id = ? AND active = 1 AND module_type = 'simple_list'");
        $own->execute([$moduleId, $uid]);
        if (!$own->fetchColumn()) json_out(['error' => 'Daily list module not found'], 404);
        $label = clean_title($in['label'] ?? '');
        $points = clean_points($in['points'] ?? null) ?? 0;
        $scope = (string)($in['scope'] ?? 'day');
        $date = need_date($in['date'] ?? null);
        if (!in_array($scope, ['day', 'plan'], true)) json_out(['error' => 'invalid item scope'], 400);
        $repeatMode = $scope === 'plan' ? (string)($in['repeat_mode'] ?? 'none') : 'none';
        if (!in_array($repeatMode, ['none', 'daily', 'weekly'], true)) json_out(['error' => 'invalid repeat setting'], 400);
        $weekStart = week_start($date);
        $startsOn = $date;
        $plannedWeek = $scope === 'plan' && $repeatMode === 'none' ? $weekStart : null;
        $count = $pdo->prepare('SELECT COUNT(*) FROM custom_module_items WHERE user_id = ? AND module_id = ? AND active = 1');
        $count->execute([$uid, $moduleId]);
        if ((int)$count->fetchColumn() >= 60) json_out(['error' => 'List limit reached for this module (60)'], 400);
        $next = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM custom_module_items WHERE user_id = ? AND module_id = ?');
        $next->execute([$uid, $moduleId]);
        $pdo->prepare('INSERT INTO custom_module_items (user_id, module_id, label, points, ask_detail, repeat_mode, starts_on, planned_week_start, sort_order) VALUES (?,?,?,?,0,?,?,?,?)')
            ->execute([$uid, $moduleId, $label, $points, $repeatMode, $startsOn, $plannedWeek, (int)$next->fetchColumn()]);
        json_out(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
    }
    case 'cm_shopping_item_add': {
        $moduleId = (int)($in['module_id'] ?? 0);
        need_id($moduleId);
        $own = $pdo->prepare("SELECT id FROM custom_modules WHERE id = ? AND user_id = ? AND active = 1 AND module_type = 'shopping_list'");
        $own->execute([$moduleId, $uid]);
        if (!$own->fetchColumn()) json_out(['error' => 'shopping-list module not found'], 404);
        $label = clean_title($in['label'] ?? '');
        $count = $pdo->prepare('SELECT COUNT(*) FROM custom_module_items WHERE user_id = ? AND module_id = ? AND active = 1');
        $count->execute([$uid, $moduleId]);
        if ((int)$count->fetchColumn() >= 60) json_out(['error' => 'List limit reached (60 items)'], 400);
        $next = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM custom_module_items WHERE user_id = ? AND module_id = ?');
        $next->execute([$uid, $moduleId]);
        $pdo->prepare('INSERT INTO custom_module_items (user_id, module_id, label, points, ask_detail, sort_order) VALUES (?,?,?,0,0,?)')
            ->execute([$uid, $moduleId, $label, (int)$next->fetchColumn()]);
        json_out(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
    }
    case 'cm_shopping_item_toggle': {
        need_id($id);
        $own = $pdo->prepare("SELECT i.id FROM custom_module_items i JOIN custom_modules m ON m.user_id = i.user_id AND m.id = i.module_id
                              WHERE i.id = ? AND i.user_id = ? AND i.active = 1 AND m.active = 1 AND m.module_type = 'shopping_list'");
        $own->execute([$id, $uid]);
        if (!$own->fetchColumn()) json_out(['error' => 'shopping-list item not found'], 404);
        $pdo->prepare('UPDATE custom_module_items SET checked = ? WHERE id = ? AND user_id = ? AND active = 1')
            ->execute([empty($in['checked']) ? 0 : 1, $id, $uid]);
        json_out(['ok' => true]);
    }
    case 'cm_item_update': {
        need_id($id);
        $label = clean_title($in['label'] ?? '');
        $points = clean_points($in['points'] ?? null) ?? 0;
        // Points already earned on past days keep the value they had when checked.
        $pdo->prepare('UPDATE custom_module_items SET label = ?, points = ?, ask_detail = ? WHERE id = ? AND user_id = ? AND active = 1')
            ->execute([$label, $points, empty($in['ask_detail']) ? 0 : 1, $id, $uid]);
        json_out(['ok' => true]);
    }
    case 'cm_item_remove': {
        need_id($id);
        $pdo->prepare('UPDATE custom_module_items SET active = 0 WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        json_out(['ok' => true]);
    }
    case 'cm_check': {
        need_id($id);
        $date = need_date($in['date'] ?? null);
        $item = $pdo->prepare("SELECT i.points FROM custom_module_items i JOIN custom_modules m ON m.user_id = i.user_id AND m.id = i.module_id
                               WHERE i.id = ? AND i.user_id = ? AND i.active = 1 AND m.active = 1 AND m.module_type = 'daily_check'");
        $item->execute([$id, $uid]);
        $row = $item->fetch();
        if (!$row) json_out(['error' => 'input not found'], 404);
        if (!empty($in['checked'])) {
            $pdo->prepare('INSERT INTO custom_module_entries (user_id, item_id, entry_date, points) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE user_id = user_id')
                ->execute([$uid, $id, $date, (int)$row['points']]);
        } else {
            $pdo->prepare('DELETE FROM custom_module_entries WHERE user_id = ? AND item_id = ? AND entry_date = ?')->execute([$uid, $id, $date]);
        }
        json_out(['ok' => true]);
    }
    case 'cm_list_check': {
        need_id($id);
        $date = need_date($in['date'] ?? null);
        $itemQ = $pdo->prepare("SELECT i.points, i.repeat_mode, i.starts_on, i.planned_week_start
                                FROM custom_module_items i JOIN custom_modules m ON m.user_id = i.user_id AND m.id = i.module_id
                                WHERE i.id = ? AND i.user_id = ? AND i.active = 1 AND m.active = 1 AND m.module_type = 'simple_list'");
        $itemQ->execute([$id, $uid]);
        $item = $itemQ->fetch();
        if (!$item) json_out(['error' => 'list item not found'], 404);
        $ws = week_start($date);
        $we = week_end($ws);
        $mode = (string)$item['repeat_mode'];
        $plannedWeek = $item['planned_week_start'] === null ? null : (string)$item['planned_week_start'];
        $startsOn = $item['starts_on'] === null ? null : (string)$item['starts_on'];
        $weeklyScope = $mode === 'weekly' || ($mode === 'none' && $plannedWeek !== null);
        if ($startsOn === null || $date < $startsOn || ($mode === 'none' && ($plannedWeek !== null ? $plannedWeek !== $ws : $startsOn !== $date))) {
            json_out(['error' => 'list item is not scheduled for this date'], 400);
        }
        $checked = !empty($in['checked']);
        if ($weeklyScope) {
            $pdo->beginTransaction();
            try {
                $lock = $pdo->prepare('SELECT id FROM custom_module_items WHERE id = ? AND user_id = ? AND active = 1 FOR UPDATE');
                $lock->execute([$id, $uid]);
                if (!$lock->fetchColumn()) { $pdo->rollBack(); json_out(['error' => 'list item is no longer active'], 404); }
                if ($checked) {
                    $exists = $pdo->prepare('SELECT 1 FROM custom_module_entries WHERE user_id = ? AND item_id = ? AND entry_date BETWEEN ? AND ? LIMIT 1');
                    $exists->execute([$uid, $id, $ws, $we]);
                    if (!$exists->fetchColumn()) $pdo->prepare('INSERT INTO custom_module_entries (user_id, item_id, entry_date, points) VALUES (?,?,?,?)')->execute([$uid, $id, $date, (int)$item['points']]);
                } else {
                    $pdo->prepare('DELETE FROM custom_module_entries WHERE user_id = ? AND item_id = ? AND entry_date BETWEEN ? AND ?')->execute([$uid, $id, $ws, $we]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        } elseif ($checked) {
            $pdo->prepare('INSERT INTO custom_module_entries (user_id, item_id, entry_date, points) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE user_id = user_id')
                ->execute([$uid, $id, $date, (int)$item['points']]);
        } else {
            $pdo->prepare('DELETE FROM custom_module_entries WHERE user_id = ? AND item_id = ? AND entry_date = ?')->execute([$uid, $id, $date]);
        }
        json_out(['ok' => true]);
    }
    case 'cm_detail': {
        need_id($id);
        $date = need_date($in['date'] ?? null);
        $item = $pdo->prepare("SELECT i.ask_detail FROM custom_module_items i JOIN custom_modules m ON m.user_id = i.user_id AND m.id = i.module_id
                               WHERE i.id = ? AND i.user_id = ? AND i.active = 1 AND m.active = 1 AND m.module_type = 'daily_check'");
        $item->execute([$id, $uid]);
        $row = $item->fetch();
        if (!$row || !(int)$row['ask_detail']) json_out(['error' => 'this input does not collect details'], 400);
        $pdo->prepare('UPDATE custom_module_entries SET detail = ? WHERE user_id = ? AND item_id = ? AND entry_date = ?')
            ->execute([clean_cm_detail($in['detail'] ?? ''), $uid, $id, $date]);
        json_out(['ok' => true]);
    }

    case 'goal_type_add': {
        $label = trim((string)($in['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 80) json_out(['error' => 'Goal name must be 1–80 characters'], 400);
        $key = 'g' . bin2hex(random_bytes(12));
        $pdo->prepare('INSERT INTO user_goal_types (user_id, goal_key, label) VALUES (?,?,?)')
            ->execute([$uid, $key, $label]);
        json_out(['ok' => true, 'key' => $key]);
    }
    case 'goal_type_remove': {
        $key = (string)($in['goal_type'] ?? '');
        $pdo->prepare('UPDATE user_goal_types SET active = 0 WHERE user_id = ? AND goal_key = ?')->execute([$uid, $key]);
        json_out(['ok' => true]);
    }
    case 'goal_type_rename': {
        $key = (string)($in['goal_type'] ?? '');
        $label = trim((string)($in['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 80) json_out(['error' => 'Category name must be 1–80 characters'], 400);
        $pdo->prepare('UPDATE user_goal_types SET label = ? WHERE user_id = ? AND goal_key = ? AND active = 1')->execute([$label, $uid, $key]);
        json_out(['ok' => true]);
    }

    // ---- Spending ----
    case 'expense_add': {
        $amount = cents($in['amount'] ?? null, false, true);
        if ($amount === 0) json_out(['error' => 'amount cannot be zero'], 400);
        $desc = trim((string)($in['description'] ?? ''));
        if (!is_encrypted_text($desc) && mb_strlen($desc) > 255) json_out(['error' => 'description too long'], 400);
        $pdo->prepare('INSERT INTO expenses (user_id, expense_date, amount_cents, description, category_id) VALUES (?,?,?,?,?)')
            ->execute([$uid, need_date($in['date'] ?? null), $amount, $desc, category_id_for($in['category'] ?? '')]);
        json_out(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
    }
    case 'expense_delete': {
        need_id($id);
        $pdo->prepare('DELETE FROM expenses WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        json_out(['ok' => true]);
    }
    case 'category_add': {
        category_id_for($in['name'] ?? '');
        json_out(['ok' => true]);
    }
    case 'category_delete': {
        need_id($id);
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE expenses SET category_id = NULL WHERE user_id = ? AND category_id = ?')->execute([$uid, $id]);
        $pdo->prepare('DELETE FROM categories WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        $pdo->commit();
        json_out(['ok' => true]);
    }

    // ---- Point rules ----
    case 'rule_add': {
        $pattern = trim((string)($in['pattern'] ?? ''));
        if ($pattern === '' || mb_strlen($pattern) > 100) json_out(['error' => 'pattern must be 1-100 characters'], 400);
        $pts = clean_points($in['points'] ?? null);
        if ($pts === null) json_out(['error' => 'points required'], 400);
        $pdo->prepare('INSERT INTO point_rules (user_id, pattern, points) VALUES (?,?,?)')->execute([$uid, $pattern, $pts]);
        json_out(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
    }
    case 'rule_delete': {
        need_id($id);
        $pdo->prepare('DELETE FROM point_rules WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        json_out(['ok' => true]);
    }
    case 'rules_apply': {
        // Re-score tasks whose points came from rules (or have none); manual points are left alone
        $rules = load_rules();
        $st = $pdo->prepare("SELECT id, title FROM tasks WHERE user_id = ? AND (points_source = 'rule' OR points IS NULL)");
        $st->execute([$uid]);
        $rows = $st->fetchAll();
        foreach (array_chunk($rows, 250) as $chunk) {
            $pointsCase = 'CASE id'; $sourceCase = 'CASE id'; $ids = []; $pointsParams = []; $sourceParams = [];
            foreach ($chunk as $r) {
                $taskId = (int)$r['id']; $points = match_points($r['title'], $rules);
                $pointsCase .= ' WHEN ? THEN ?'; $pointsParams[] = $taskId; $pointsParams[] = $points;
                $sourceCase .= ' WHEN ? THEN ?'; $sourceParams[] = $taskId; $sourceParams[] = $points !== null ? 'rule' : null;
                $ids[] = $taskId;
            }
            $in = implode(',', array_fill(0, count($ids), '?'));
            $params = [...$pointsParams, ...$sourceParams, $uid, ...$ids];
            $pdo->prepare('UPDATE tasks SET points = ' . $pointsCase . ' END, points_source = ' . $sourceCase . ' END WHERE user_id = ? AND id IN (' . $in . ')')->execute($params);
        }
        json_out(['ok' => true, 'updated' => count($rows)]);
    }

    default:
        json_out(['error' => 'unknown action'], 400);
    }
}
