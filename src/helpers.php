<?php
declare(strict_types=1);

function need_date(mixed $v): string {
    $s = (string)$v;
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) json_out(['error' => 'bad date'], 400);
    return $s;
}

function user_week_starts_on(): int {
    static $startDow = null;
    if ($startDow !== null) return $startDow;
    $uid = auth_user_id();
    if (isset($GLOBALS['auth_user_row']) && array_key_exists('week_starts_on', $GLOBALS['auth_user_row'])) {
        $value = $GLOBALS['auth_user_row']['week_starts_on'];   // already loaded by require_auth()
    } else {
        $st = db()->prepare('SELECT week_starts_on FROM users WHERE id = ?');
        $st->execute([$uid]);
        $value = $st->fetchColumn();
    }
    if ($value === false || $value === null) {
        $startDow = (config()['week_starts_on'] ?? 'monday') === 'sunday' ? 0 : 1;
        return $startDow;
    }
    $startDow = max(0, min(6, (int)$value));
    return $startDow;
}

function week_start(string $date): string {
    $startDow = user_week_starts_on();
    $d = new DateTimeImmutable($date);
    $diff = ((int)$d->format('w') - $startDow + 7) % 7;
    return $d->modify("-$diff days")->format('Y-m-d');
}

function user_module_layouts(int $uid, string $scope): array {
    $column = $scope === 'day' ? 'day_module_layouts' : 'plan_module_layouts';
    if (isset($GLOBALS['auth_user_row']) && (int)($GLOBALS['auth_user_row']['id'] ?? 0) === $uid && array_key_exists($column, $GLOBALS['auth_user_row'])) {
        $raw = (string)($GLOBALS['auth_user_row'][$column] ?? '');
    } else {
        $q = db()->prepare("SELECT {$column} FROM users WHERE id = ?");
        $q->execute([$uid]);
        $raw = (string)$q->fetchColumn();
    }
    $layouts = json_decode($raw, true);
    if (!is_array($layouts)) return [];
    $clean = [];
    foreach ($layouts as $key => $layout) {
        if (is_string($key) && preg_match('/^(tasks|budget|goals|assignments|points|(?:cm|mod)-[0-9]+)$/', $key) && in_array($layout, ['modules', 'list'], true)) $clean[$key] = $layout;
    }
    return $clean;
}

function day_view_payload(string $date): array {
    $pdo = db();
    $uid = auth_user_id();
    $ws = week_start($date);
    $we = week_end($ws);

    $st = $pdo->prepare('SELECT id, title, notes, task_date, points, points_source, sort_order, done
                         FROM tasks WHERE user_id = ? AND task_date = ? ORDER BY done, sort_order, id');
    $st->execute([$uid, $date]);
    $tasks = fix_tasks($st->fetchAll());

    $st = $pdo->prepare('SELECT id, title, notes, task_date, points, points_source, sort_order, done
                         FROM tasks WHERE user_id = ? AND task_date < ? AND done = 0 ORDER BY task_date, sort_order, id LIMIT 50');
    $st->execute([$uid, $date]);
    $carried = fix_tasks($st->fetchAll());

    $st = $pdo->prepare('SELECT e.id, e.amount_cents, e.description, c.name AS category
                         FROM expenses e LEFT JOIN categories c ON c.id = e.category_id AND c.user_id = e.user_id
                         WHERE e.user_id = ? AND e.expense_date = ? ORDER BY e.id DESC');
    $st->execute([$uid, $date]);
    $expenses = $st->fetchAll();
    foreach ($expenses as &$e) { $e['id'] = (int)$e['id']; $e['amount_cents'] = (int)$e['amount_cents']; }
    unset($e);

    if (isset($GLOBALS['auth_user_row']) && (int)($GLOBALS['auth_user_row']['id'] ?? 0) === $uid
        && array_key_exists('day_module_order', $GLOBALS['auth_user_row'])
        && array_key_exists('day_module_layouts', $GLOBALS['auth_user_row'])) {
        $pref = $GLOBALS['auth_user_row'];
    } else {
        $prefs = $pdo->prepare('SELECT day_module_order, day_module_layouts FROM users WHERE id = ?');
        $prefs->execute([$uid]);
        $pref = $prefs->fetch() ?: [];
    }
    $dayOrder = json_decode((string)($pref['day_module_order'] ?? '[]'), true);
    if (!is_array($dayOrder)) $dayOrder = [];
    $dayLayouts = json_decode((string)($pref['day_module_layouts'] ?? '[]'), true);
    if (!is_array($dayLayouts)) $dayLayouts = [];
    $dayLayouts = array_filter($dayLayouts, static fn($layout, $key): bool => is_string($key) && preg_match('/^(tasks|budget|goals|assignments|(?:cm|mod)-[0-9]+)$/', $key) && in_array($layout, ['modules', 'list'], true), ARRAY_FILTER_USE_BOTH);
    return [
        'date'       => $date,
        'tasks'      => $tasks,
        'carried'    => $carried,
        'expenses'   => $expenses,
        'goals'      => day_goals($date),
        'categories' => all_categories(),
        'week'       => week_summary($ws),
        'day_progress' => day_progress($date, $ws, $we),
        'custom_modules' => custom_modules_for_day($date),
        'lms_enabled' => lms_settings_payload($uid)['enabled'],
        'lms_assignments' => lms_assignments_for_range($date, $date),
        'day_module_order' => array_values(array_filter($dayOrder, 'is_string')),
        'day_module_layouts' => $dayLayouts,
    ];
}

function week_end(string $start): string {
    return (new DateTimeImmutable($start))->modify('+6 days')->format('Y-m-d');
}

function need_id(int $id): void {
    if ($id < 1) json_out(['error' => 'bad id'], 400);
}

function clean_title(mixed $v): string {
    $t = trim((string)$v);
    if ($t === '' || mb_strlen($t) > 255) json_out(['error' => 'title must be 1-255 characters'], 400);
    return $t;
}

function is_encrypted_text(mixed $v): bool {
    return is_string($v) && strlen($v) <= 40000 && preg_match('/^sts1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $v) === 1;
}

function clean_notes(mixed $v): ?string {
    $n = trim((string)$v);
    if (is_encrypted_text($n)) return $n;
    if (mb_strlen($n) > 5000) json_out(['error' => 'notes too long'], 400);
    return $n === '' ? null : $n;
}

function clean_points(mixed $v, int $max = 100): ?int {
    if ($v === null || $v === '') return null;
    if (!is_numeric($v) || (int)$v != $v || $v < 0 || $v > $max) json_out(['error' => "points must be 0-$max"], 400);
    return (int)$v;
}

function cents(mixed $v, bool $allowNull = false, bool $allowNegative = false): ?int {
    $s = str_replace(['$', ','], '', trim((string)$v));
    if ($s === '') {
        if ($allowNull) return null;
        json_out(['error' => 'amount required'], 400);
    }
    $pattern = $allowNegative ? '/^-?\d{1,7}(\.\d{1,2})?$/' : '/^\d{1,7}(\.\d{1,2})?$/';
    if (!preg_match($pattern, $s)) json_out(['error' => 'bad amount'], 400);
    $negative = str_starts_with($s, '-');
    $unsigned = $negative ? substr($s, 1) : $s;
    [$dollars, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');
    $cents = (int)str_pad($fraction, 2, '0');
    $total = ((int)$dollars * 100) + $cents;
    return $negative ? -$total : $total;
}

function load_rules(): array {
    $st = db()->prepare('SELECT pattern, points FROM point_rules WHERE user_id = ?');
    $st->execute([auth_user_id()]);
    return $st->fetchAll();
}

// Longest matching substring wins (case-insensitive)
function match_points(string $title, array $rules): ?int {
    $best = null; $bestLen = -1;
    $hay = mb_strtolower($title);
    foreach ($rules as $r) {
        $p = mb_strtolower($r['pattern']);
        if ($p !== '' && mb_strpos($hay, $p) !== false && mb_strlen($p) > $bestLen) {
            $best = (int)$r['points']; $bestLen = mb_strlen($p);
        }
    }
    return $best;
}

function lms_allowed_host(string $url): ?string {
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || !empty($parts['user']) || !empty($parts['pass']) || empty($parts['host'])
        || (isset($parts['port']) && (int)$parts['port'] !== 443)) return null;
    $host = strtolower(rtrim((string)$parts['host'], '.'));
    return in_array($host, ['learningsuite.byu.edu', 'byu.instructure.com'], true) ? $host : null;
}

function lms_fetch_ics(string $url): string {
    $host = lms_allowed_host($url);
    if ($host === null || !function_exists('curl_init')) throw new RuntimeException('Use an HTTPS .ics link from BYU Learning Suite or BYU Canvas.');
    $ips = [];
    foreach (dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
        $ip = $record['ip'] ?? $record['ipv6'] ?? null;
        if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new RuntimeException('The LMS feed host resolved to a non-public address.');
        }
        if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)) $ips[] = $ip;
    }
    if (!$ips) throw new RuntimeException('Could not resolve the LMS feed host.');
    $body = ''; $tooLarge = false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
        CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RESOLVE => array_map(static fn(string $ip): string => $host . ':443:' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip), $ips),
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$tooLarge): int {
            if (strlen($body) + strlen($chunk) > 5_000_000) { $tooLarge = true; return 0; }
            $body .= $chunk; return strlen($chunk);
        },
        CURLOPT_USERAGENT => 'StriveToStride-LMS-Sync/1.0',
    ]);
    $ok = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $error = curl_error($ch); curl_close($ch);
    if ($tooLarge) throw new RuntimeException('The LMS feed exceeds the 5 MB import limit.');
    if ($ok === false || $status !== 200) {
        if ($status >= 300 && $status < 400) throw new RuntimeException('The LMS feed redirected; use the final BYU feed URL.');
        throw new RuntimeException('The server could not retrieve the LMS feed' . ($status > 0 ? ' (HTTP ' . $status . ')' : '') . '. Check the feed URL and try again.');
    }
    return $body;
}

function lms_parse_ics(string $ics, string $from, string $to, string $timezone = 'UTC'): array {
    try { $targetZone = new DateTimeZone($timezone); }
    catch (Throwable) { $targetZone = new DateTimeZone('UTC'); }
    $upper = strtoupper($ics);
    if (!str_contains($upper, 'BEGIN:VCALENDAR') || !str_contains($upper, 'END:VCALENDAR')) throw new RuntimeException('The selected link did not return a valid iCalendar feed.');
    $ics = preg_replace("/\\r?\\n[ \\t]/", '', $ics) ?? '';
    preg_match_all('/BEGIN:VEVENT\\s*(.*?)\\s*END:VEVENT/s', $ics, $events);
    if (count($events[1]) > 10000) throw new RuntimeException('The feed contains too many events.');
    $out = [];
    foreach ($events[1] as $event) {
        $fields = [];
        foreach (preg_split('/\\r?\\n/', $event) as $line) {
            if (preg_match('/^(UID|SUMMARY|DTSTART|DTEND|RECURRENCE-ID|STATUS)((?:;[^:]*)?):(.*)$/i', $line, $m)) {
                $key = strtoupper($m[1]); $fields[$key] = trim($m[3]);
                $fields[$key . '_PARAMS'] = ltrim($m[2], ';');
                if (in_array($key, ['DTSTART', 'DTEND'], true) && preg_match('/(?:^|;)TZID=([^;]+)/i', ltrim($m[2], ';'), $tz)) $fields[$key . '_TZID'] = trim($tz[1], '"');
            }
        }
        if (strtoupper($fields['STATUS'] ?? '') === 'CANCELLED' || empty($fields['UID']) || empty($fields['SUMMARY']) || empty($fields['DTSTART'])) continue;
        $parseDateTime = static function (string $value, string $tzid) use ($targetZone): ?DateTimeImmutable {
            if (preg_match('/^\\d{8}$/', $value)) {
                return DateTimeImmutable::createFromFormat('!Ymd', $value, $targetZone) ?: null;
            }
            if (preg_match('/^\\d{8}T\\d{6}Z$/', $value)) {
                return DateTimeImmutable::createFromFormat('!Ymd\\THis\\Z', $value, new DateTimeZone('UTC')) ?: null;
            }
            if (preg_match('/^\\d{8}T\\d{6}$/', $value)) {
                $eventZone = $targetZone;
                if ($tzid !== '') {
                    try { $eventZone = new DateTimeZone($tzid); }
                    catch (Throwable) { $eventZone = $targetZone; }
                }
                return DateTimeImmutable::createFromFormat('!Ymd\\THis', $value, $eventZone) ?: null;
            }
            return null;
        };
        $start = $fields['DTSTART'];
        $startAt = $parseDateTime($start, (string)($fields['DTSTART_TZID'] ?? ''));
        if (!$startAt) continue;

        // iCalendar DTEND is exclusive. For a date range, use the final included
        // date as the assignment due date; fall back to DTSTART for single-day or
        // malformed ranges.
        $dueAt = $startAt;
        $end = (string)($fields['DTEND'] ?? '');
        if ($end !== '') {
            $endAt = $parseDateTime($end, (string)($fields['DTEND_TZID'] ?? ''));
            if ($endAt && $endAt > $startAt) {
                $allDayEnd = preg_match('/^\\d{8}$/', $end) === 1;
                $candidate = $endAt->modify($allDayEnd ? '-1 day' : '-1 second');
                if ($candidate >= $startAt) $dueAt = $candidate;
            }
        }
        $date = $dueAt->setTimezone($targetZone)->format('Y-m-d');
        if ($date < $from || $date > $to) continue;
        $title = strtr($fields['SUMMARY'], ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\\;' => ';', '\\\\' => '\\']);
        $uid = $fields['UID'] . (isset($fields['RECURRENCE-ID']) ? '|' . $fields['RECURRENCE-ID'] : '');
        $out[] = ['external_uid' => mb_substr($uid, 0, 512), 'title' => mb_substr($title, 0, 1000), 'due_date' => $date];
        if (count($out) > 500) throw new RuntimeException('This week has more than 500 assignments in the feed. Narrow the feed or add exclusion phrases.');
    }
    return $out;
}

function lms_settings_payload(int $uid): array {
    static $cache = [];
    if (array_key_exists($uid, $cache)) return $cache[$uid];
    $pdo = db();
    $s = $pdo->prepare('SELECT enabled, use_task_point_rules, combine_points, due_date_offset_days FROM lms_settings WHERE user_id = ?'); $s->execute([$uid]);
    $config = $s->fetch() ?: ['enabled' => 0, 'use_task_point_rules' => 1, 'combine_points' => 0, 'due_date_offset_days' => 0];
    $q = $pdo->prepare('SELECT id, label, feed_url FROM lms_sources WHERE user_id = ? AND active = 1 ORDER BY id'); $q->execute([$uid]);
    $sources = [];
    foreach ($q->fetchAll() as $row) $sources[] = ['id' => (int)$row['id'], 'label' => (string)$row['label'], 'host' => lms_allowed_host((string)$row['feed_url'])];
    $q = $pdo->prepare("SELECT id, rule_type, pattern, points FROM lms_rules WHERE user_id = ? ORDER BY rule_type, pattern"); $q->execute([$uid]);
    $rules = $q->fetchAll();
    foreach ($rules as &$rule) { $rule['id'] = (int)$rule['id']; $rule['points'] = $rule['points'] === null ? null : (int)$rule['points']; } unset($rule);
    $q = $pdo->prepare('SELECT id, pattern, points FROM point_rules WHERE user_id = ? ORDER BY pattern'); $q->execute([$uid]);
    $taskRules = $q->fetchAll(); foreach ($taskRules as &$rule) { $rule['id'] = (int)$rule['id']; $rule['points'] = (int)$rule['points']; } unset($rule);
    return $cache[$uid] = ['enabled' => (bool)$config['enabled'], 'use_task_point_rules' => (bool)$config['use_task_point_rules'], 'combine_points' => (bool)$config['combine_points'], 'due_date_offset_days' => (int)$config['due_date_offset_days'], 'sources' => $sources,
        'exclude_rules' => array_values(array_filter($rules, static fn($r) => $r['rule_type'] === 'exclude')),
        'point_rules' => array_values(array_filter($rules, static fn($r) => $r['rule_type'] === 'points')), 'task_rules' => $taskRules];
}

function lms_assignments_for_range(string $from, string $to): array {
    $q = db()->prepare('SELECT a.id, a.source_id, a.assignment_title, a.due_date, a.source_due_date, a.due_date_override, a.points, a.points_source, a.completed, a.completed_on, s.label AS source_label FROM lms_assignments a JOIN lms_sources s ON s.id = a.source_id AND s.user_id = a.user_id WHERE a.user_id = ? AND a.active = 1 AND a.dismissed = 0 AND s.active = 1 AND a.due_date BETWEEN ? AND ? ORDER BY a.completed, a.due_date, a.assignment_title, a.id');
    $q->execute([auth_user_id(), $from, $to]);
    $rows = $q->fetchAll(); foreach ($rows as &$row) { $row['id'] = (int)$row['id']; $row['source_id'] = (int)$row['source_id']; $row['points'] = $row['points'] === null ? null : (int)$row['points']; $row['completed'] = (bool)$row['completed']; } unset($row);
    return $rows;
}

// Returns [points, source]. A number typed by the user wins over rules.
function resolve_points(string $title, mixed $raw): array {
    $manual = clean_points($raw);
    if ($manual !== null) return [$manual, 'manual'];
    $r = match_points($title, load_rules());
    return [$r, $r !== null ? 'rule' : null];
}

function category_id_for(mixed $name): ?int {
    $name = trim((string)$name);
    if ($name === '') return null;
    if (mb_strlen($name) > 50) json_out(['error' => 'category name too long'], 400);
    $uid = auth_user_id();
    $st = db()->prepare('SELECT id FROM categories WHERE user_id = ? AND name = ?');
    $st->execute([$uid, $name]);
    $id = $st->fetchColumn();
    if ($id) return (int)$id;
    db()->prepare('INSERT INTO categories (user_id, name) VALUES (?,?)')->execute([$uid, $name]);
    return (int)db()->lastInsertId();
}

function week_summary(string $ws): array {
    $we = week_end($ws);
    $pdo = db();
    $uid = auth_user_id();
    $lms = lms_settings_payload($uid);
    $combineLmsPoints = $lms['enabled'] && $lms['combine_points'];

    // One round trip for the plan row, one for task points, one for LMS points, one for spending.
    $st = $pdo->prepare('SELECT
            (SELECT budget_cents FROM weeks WHERE user_id = ? AND week_start = ?) AS budget_cents,
            (SELECT points_goal FROM points_plans WHERE user_id = ? AND week_start = ?) AS points_goal,
            (SELECT lms_points_goal FROM points_plans WHERE user_id = ? AND week_start = ?) AS lms_points_goal');
    $st->execute([$uid, $ws, $uid, $ws, $uid, $ws]);
    $plan = $st->fetch() ?: ['budget_cents' => null, 'points_goal' => null, 'lms_points_goal' => null];

    // Planned = tasks scheduled this week; done = completed this week (a task may be scheduled earlier).
    $st = $pdo->prepare('SELECT
            COALESCE(SUM(CASE WHEN task_date BETWEEN ? AND ? THEN points ELSE 0 END), 0) AS planned,
            COALESCE(SUM(CASE WHEN done = 1 AND completed_on BETWEEN ? AND ? THEN points ELSE 0 END), 0) AS done
         FROM tasks WHERE user_id = ? AND (task_date BETWEEN ? AND ? OR (done = 1 AND completed_on BETWEEN ? AND ?))');
    $st->execute([$ws, $we, $ws, $we, $uid, $ws, $we, $ws, $we]);
    $taskRow = $st->fetch() ?: ['planned' => 0, 'done' => 0];
    $taskPlanned = (int)$taskRow['planned'];
    $taskDone = (int)$taskRow['done'];

    $lmsPlanned = 0;
    $lmsDone = 0;
    if ($lms['enabled']) {
        $st = $pdo->prepare('SELECT
                COALESCE(SUM(CASE WHEN due_date BETWEEN ? AND ? THEN points ELSE 0 END), 0) AS planned,
                COALESCE(SUM(CASE WHEN completed = 1 AND completed_on BETWEEN ? AND ? THEN points ELSE 0 END), 0) AS done
             FROM lms_assignments
             WHERE user_id = ? AND active = 1 AND dismissed = 0 AND points IS NOT NULL
               AND (due_date BETWEEN ? AND ? OR completed_on BETWEEN ? AND ?)');
        $st->execute([$ws, $we, $ws, $we, $uid, $ws, $we, $ws, $we]);
        $lmsRow = $st->fetch() ?: ['planned' => 0, 'done' => 0];
        $lmsPlanned = (int)$lmsRow['planned'];
        $lmsDone = (int)$lmsRow['done'];
    }

    $st = $pdo->prepare('SELECT COALESCE(SUM(amount_cents),0) FROM expenses WHERE user_id = ? AND expense_date BETWEEN ? AND ?');
    $st->execute([$uid, $ws, $we]);
    $spent = (int)$st->fetchColumn();

    return [
        'week_start'     => $ws,
        'week_end'       => $we,
        'budget_cents'   => $plan['budget_cents'] === null ? null : (int)$plan['budget_cents'],
        'points_goal'    => $plan['points_goal'] === null ? null : (int)$plan['points_goal'],
        'lms_points_goal' => $plan['lms_points_goal'] === null ? null : (int)$plan['lms_points_goal'],
        'lms_combine_points' => $combineLmsPoints,
        'lms_planned_points' => $lmsPlanned,
        'lms_done_points' => $lmsDone,
        'spent_cents'    => $spent,
        'planned_points' => $taskPlanned + ($combineLmsPoints ? $lmsPlanned : 0),
        // Custom-module points remain attached to their module; LMS points can be included by preference.
        'done_points'    => $taskDone + ($combineLmsPoints ? $lmsDone : 0),
    ];
}

function day_progress(string $date, string $ws, string $we): array {
    $uid = auth_user_id();
    $lms = lms_settings_payload($uid);
    $pointsToday = db()->prepare('SELECT COALESCE(SUM(points),0) FROM tasks WHERE user_id = ? AND done = 1 AND completed_on = ?');
    $pointsToday->execute([$uid, $date]);
    $pointsTodayValue = (int)$pointsToday->fetchColumn();
    if ($lms['enabled'] && $lms['combine_points']) {
        $assignmentToday = db()->prepare('SELECT COALESCE(SUM(points),0) FROM lms_assignments WHERE user_id = ? AND active = 1 AND dismissed = 0 AND completed = 1 AND points IS NOT NULL AND completed_on = ?');
        $assignmentToday->execute([$uid, $date]);
        $pointsTodayValue += (int)$assignmentToday->fetchColumn();
    }
    $pointsBefore = 0;
    $spentBefore = 0;
    if ($date > $ws) {
        $previousDate = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
        $pointsBeforeQ = db()->prepare('SELECT COALESCE(SUM(points),0) FROM tasks WHERE user_id = ? AND done = 1 AND completed_on BETWEEN ? AND ?');
        $pointsBeforeQ->execute([$uid, $ws, $previousDate]);
        $pointsBefore = (int)$pointsBeforeQ->fetchColumn();
        if ($lms['enabled'] && $lms['combine_points']) {
            $assignmentBefore = db()->prepare('SELECT COALESCE(SUM(points),0) FROM lms_assignments WHERE user_id = ? AND active = 1 AND dismissed = 0 AND completed = 1 AND points IS NOT NULL AND completed_on BETWEEN ? AND ?');
            $assignmentBefore->execute([$uid, $ws, $previousDate]);
            $pointsBefore += (int)$assignmentBefore->fetchColumn();
        }
        $spentBeforeQ = db()->prepare('SELECT COALESCE(SUM(amount_cents),0) FROM expenses WHERE user_id = ? AND expense_date BETWEEN ? AND ?');
        $spentBeforeQ->execute([$uid, $ws, $previousDate]);
        $spentBefore = (int)$spentBeforeQ->fetchColumn();
    }
    $daysLeft = (int)((new DateTimeImmutable($date))->diff(new DateTimeImmutable($we))->days) + 1;
    return [
        'points_today' => $pointsTodayValue,
        'points_before_today' => $pointsBefore,
        'spent_before_today_cents' => $spentBefore,
        'days_left' => max(1, $daysLeft),
    ];
}

function fix_tasks(array $rows): array {
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['done'] = (bool)$r['done'];
        $r['points'] = $r['points'] === null ? null : (int)$r['points'];
        if (isset($r['sort_order'])) $r['sort_order'] = (int)$r['sort_order'];
    }
    return $rows;
}

function goal_check_dates(int $uid, string $ws, string $we): array {
    $st = db()->prepare('SELECT goal_id, check_date FROM goal_plan_checks WHERE user_id = ? AND check_date BETWEEN ? AND ? ORDER BY check_date');
    $st->execute([$uid, $ws, $we]);
    $dates = [];
    foreach ($st->fetchAll() as $row) $dates[(int)$row['goal_id']][] = (string)$row['check_date'];
    return $dates;
}

function day_goals(string $date): array {
    $ws = week_start($date);
    $we = week_end($ws);
    $uid = auth_user_id();
    $st = db()->prepare(
        'SELECT p.id, p.category_key AS type, p.title, COALESCE(t.label, p.category_key) AS category, p.target_count,
            CASE WHEN p.target_count = 1
                 THEN EXISTS(SELECT 1 FROM goal_plan_checks c WHERE c.user_id = p.user_id AND c.goal_id = p.id AND c.check_date BETWEEN ? AND ?)
                 ELSE EXISTS(SELECT 1 FROM goal_plan_checks c WHERE c.user_id = p.user_id AND c.goal_id = p.id AND c.check_date = ?)
            END AS checked,
            (SELECT COUNT(DISTINCT c.check_date) FROM goal_plan_checks c WHERE c.user_id = p.user_id AND c.goal_id = p.id AND c.check_date BETWEEN ? AND ?) AS completed_count,
            (SELECT MAX(c.check_date) FROM goal_plan_checks c WHERE c.user_id = p.user_id AND c.goal_id = p.id AND c.check_date BETWEEN ? AND ?) AS completed_on
         FROM goal_plans p LEFT JOIN user_goal_types t ON t.user_id = p.user_id AND t.goal_key = p.category_key
         WHERE p.user_id = ? AND p.week_start = ? AND p.active = 1
         ORDER BY t.label, p.title, p.id'
    );
    $st->execute([$ws, $we, $date, $ws, $we, $ws, $we, $uid, $ws]);
    $rows = $st->fetchAll();
    $datesByGoal = goal_check_dates($uid, $ws, $we);
    $out = [];
    foreach ($rows as $g) {
        $completedDates = $datesByGoal[(int)$g['id']] ?? [];
        $out[] = ['id' => (int)$g['id'], 'type' => $g['type'], 'label' => $g['title'],
                  'category' => $g['category'], 'target_count' => (int)$g['target_count'], 'repeats_daily' => (int)$g['target_count'] === 7, 'checked' => (bool)$g['checked'],
                  'completed_count' => (int)$g['completed_count'], 'completed_dates' => $completedDates, 'completed_on' => $g['completed_on']];
    }
    return $out;
}

function week_goals(string $ws): array {
    $we = week_end($ws);
    $uid = auth_user_id();
    $st = db()->prepare(
        'SELECT p.id, p.category_key AS type, p.title, COALESCE(t.label, p.category_key) AS category, p.target_count,
            p.target_count AS planned,
            LEAST(p.target_count, (SELECT COUNT(DISTINCT c.check_date) FROM goal_plan_checks c WHERE c.user_id = p.user_id AND c.goal_id = p.id AND c.check_date BETWEEN ? AND ?)) AS completed
            , (SELECT MAX(c.check_date) FROM goal_plan_checks c WHERE c.user_id = p.user_id AND c.goal_id = p.id AND c.check_date BETWEEN ? AND ?) AS completed_on
         FROM goal_plans p LEFT JOIN user_goal_types t ON t.user_id = p.user_id AND t.goal_key = p.category_key
         WHERE p.user_id = ? AND p.week_start = ? AND p.active = 1 ORDER BY t.label, p.title, p.id'
    );
    $st->execute([$ws, $we, $ws, $we, $uid, $ws]);
    $rows = $st->fetchAll();
    $datesByGoal = goal_check_dates($uid, $ws, $we);
    return array_map(static function (array $r) use ($datesByGoal): array {
        $completedDates = $datesByGoal[(int)$r['id']] ?? [];
        return ['id' => (int)$r['id'], 'type' => $r['type'], 'label' => $r['title'], 'category' => $r['category'], 'target_count' => (int)$r['target_count'], 'repeats_daily' => (int)$r['target_count'] === 7, 'planned' => (int)$r['planned'], 'completed' => (int)$r['completed'], 'completed_dates' => $completedDates, 'completed_on' => $r['completed_on']];
    }, $rows);
}

function all_categories(): array {
    $st = db()->prepare('SELECT id, name FROM categories WHERE user_id = ? ORDER BY sort_order, name');
    $st->execute([auth_user_id()]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) $r['id'] = (int)$r['id'];
    return $rows;
}



function data_version(): int {
    if (isset($GLOBALS['auth_user_row']) && array_key_exists('data_version', $GLOBALS['auth_user_row'])) {
        return (int)$GLOBALS['auth_user_row']['data_version'];
    }
    $st = db()->prepare('SELECT data_version FROM users WHERE id = ?');
    $st->execute([auth_user_id()]);
    return (int)$st->fetchColumn();
}

function bump_version(): void {
    db()->prepare('UPDATE users SET data_version = data_version + 1 WHERE id = ?')->execute([auth_user_id()]);
}

// Newest modification time of the app's front-end files, so open apps notice new deployments.
function build_id(string $webDir): int {
    if (function_exists('apcu_fetch')) {
        $cached = apcu_fetch('sts_build_id', $hit);
        if ($hit && is_int($cached)) return $cached;
    }
    $newest = 0;
    foreach (['index.php', 'app.js', 'app.css', 'auth.js', 'module-settings.js', 'module-day.js', 'module-plan.js', 'module-data.js', 'sync.js', 'theme.js', 'eink.js', 'eink.css'] as $f) {
        $newest = max($newest, (int)@filemtime($webDir . '/' . $f));
    }
    if (function_exists('apcu_store')) @apcu_store('sts_build_id', $newest, 60);
    return $newest;
}



// ---------- Custom modules ----------

function clean_cm_name(mixed $v): string {
    $s = trim((string)$v);
    if ($s === '' || mb_strlen($s) > 80) json_out(['error' => 'name must be 1-80 characters'], 400);
    return $s;
}

function clean_cm_detail(mixed $v): ?string {
    $s = trim((string)$v);
    if (!is_encrypted_text($s) && mb_strlen($s) > 2000) json_out(['error' => 'details are too long (2000 characters max)'], 400);
    return $s === '' ? null : $s;
}

// The user's active modules with their active inputs (no per-day state).
function custom_modules_config(int $uid): array {
    $st = db()->prepare('SELECT id, name, module_type FROM custom_modules WHERE user_id = ? AND active = 1 ORDER BY sort_order, id');
    $st->execute([$uid]);
    $modules = [];
    foreach ($st->fetchAll() as $m) $modules[(int)$m['id']] = ['id' => (int)$m['id'], 'name' => (string)$m['name'], 'module_type' => (string)$m['module_type'], 'items' => []];
    if (!$modules) return [];
    $st = db()->prepare('SELECT id, module_id, label, points, ask_detail, repeat_mode, starts_on, planned_week_start, checked FROM custom_module_items WHERE user_id = ? AND active = 1 ORDER BY sort_order, id');
    $st->execute([$uid]);
    foreach ($st->fetchAll() as $i) {
        $mid = (int)$i['module_id'];
        if (!isset($modules[$mid])) continue;
        $modules[$mid]['items'][] = ['id' => (int)$i['id'], 'label' => (string)$i['label'], 'points' => (int)$i['points'], 'ask_detail' => (bool)$i['ask_detail'], 'repeat_mode' => (string)$i['repeat_mode'], 'starts_on' => $i['starts_on'], 'planned_week_start' => $i['planned_week_start'], 'checked' => (bool)$i['checked']];
    }
    return array_values($modules);
}

// Modules plus whether each input is checked on $date and any detail text written for it.
function custom_modules_for_day(string $date): array {
    $uid = auth_user_id();
    // Shopping lists are not scheduled by date, but their persistent checked
    // state belongs in the Day view just like other user-created modules.
    $modules = custom_modules_config($uid);
    if (!$modules) return [];
    $ws = week_start($date);
    $we = week_end($ws);
    $st = db()->prepare('SELECT item_id, entry_date, points, detail FROM custom_module_entries WHERE user_id = ? AND entry_date BETWEEN ? AND ? ORDER BY entry_date');
    $st->execute([$uid, $ws, $we]);
    $entries = [];
    foreach ($st->fetchAll() as $e) $entries[(int)$e['item_id']][] = $e;
    foreach ($modules as &$m) {
        if ($m['module_type'] === 'shopping_list') continue;
        if ($m['module_type'] === 'simple_list') {
            $q = db()->prepare("SELECT id, label, points, repeat_mode, starts_on, planned_week_start
                                FROM custom_module_items
                                WHERE user_id = ? AND module_id = ? AND active = 1 AND (
                                  (repeat_mode IN ('daily','weekly') AND starts_on <= ?) OR
                                  (repeat_mode = 'none' AND ((planned_week_start = ? AND starts_on <= ?) OR (planned_week_start IS NULL AND starts_on = ?)))
                                ) ORDER BY sort_order, id");
            $q->execute([$uid, $m['id'], $date, $ws, $date, $date]);
            $m['items'] = [];
            foreach ($q->fetchAll() as $item) {
                $itemId = (int)$item['id'];
                $history = $entries[$itemId] ?? [];
                $matching = array_values(array_filter($history, static function (array $entry) use ($date, $item): bool {
                    return $item['repeat_mode'] === 'daily' ? (string)$entry['entry_date'] === $date : true;
                }));
                $first = $matching[0] ?? null;
                $todayEntry = null;
                foreach ($history as $entry) if ((string)$entry['entry_date'] === $date) { $todayEntry = $entry; break; }
                $m['items'][] = [
                    'id' => $itemId, 'label' => (string)$item['label'], 'points' => (int)$item['points'],
                    'ask_detail' => false, 'repeat_mode' => (string)$item['repeat_mode'],
                    'checked' => $first !== null, 'earned' => $todayEntry !== null ? (int)$todayEntry['points'] : 0,
                    'completion_date' => $first !== null ? (string)$first['entry_date'] : null,
                    'scope' => $item['planned_week_start'] === null ? 'day' : 'week',
                ];
            }
            continue;
        }
        foreach ($m['items'] as &$i) {
            $dayEntries = array_values(array_filter($entries[$i['id']] ?? [], static fn(array $entry): bool => (string)$entry['entry_date'] === $date));
            $e = $dayEntries[0] ?? null;
            $i['checked'] = $e !== null;
            $i['detail'] = $e !== null && $e['detail'] !== null ? (string)$e['detail'] : '';
            $i['earned'] = $e !== null ? (int)$e['points'] : 0;
        }
        unset($i);
    }
    unset($m);
    return $modules;
}

function custom_list_modules_for_week(string $weekStart): array {
    $uid = auth_user_id();
    $weekEnd = week_end($weekStart);
    $q = db()->prepare("SELECT m.id AS module_id, m.name, i.id AS item_id, i.label, i.points, i.repeat_mode, i.starts_on, i.planned_week_start, e.entry_date, e.points AS earned
                        FROM custom_modules m
                        LEFT JOIN custom_module_items i ON i.user_id = m.user_id AND i.module_id = m.id AND i.active = 1 AND (
                          (i.repeat_mode IN ('daily','weekly') AND i.starts_on <= ?) OR
                              (i.repeat_mode = 'none' AND i.planned_week_start = ?)
                        )
                        LEFT JOIN custom_module_entries e ON e.user_id = i.user_id AND e.item_id = i.id AND e.entry_date BETWEEN ? AND ?
                        WHERE m.user_id = ? AND m.active = 1 AND m.module_type = 'simple_list'
                        ORDER BY m.sort_order, m.id, i.sort_order, i.id, e.entry_date");
    $q->execute([$weekEnd, $weekStart, $weekStart, $weekEnd, $uid]);
    $modules = [];
    foreach ($q->fetchAll() as $row) {
        $mid = (int)$row['module_id'];
        if (!isset($modules[$mid])) $modules[$mid] = ['id' => $mid, 'name' => (string)$row['name'], 'module_type' => 'simple_list', 'items' => []];
        if ($row['item_id'] === null) continue;
        $iid = (int)$row['item_id'];
        if (!isset($modules[$mid]['items'][$iid])) {
            $scheduledDays = 0;
            if ($row['repeat_mode'] === 'daily' && $row['starts_on'] !== null) {
                $scheduledStart = max($weekStart, (string)$row['starts_on']);
                $scheduledDays = (int)(new DateTimeImmutable($scheduledStart))->diff(new DateTimeImmutable($weekEnd))->days + 1;
            }
            $modules[$mid]['items'][$iid] = ['id' => $iid, 'label' => (string)$row['label'], 'points' => (int)$row['points'],
                'repeat_mode' => (string)$row['repeat_mode'], 'starts_on' => $row['starts_on'], 'planned_week_start' => $row['planned_week_start'],
                'completed_count' => 0, 'completion_dates' => [], 'earned_points' => 0, 'due_date' => $weekEnd,
                'scheduled_days' => $scheduledDays];
        }
        if ($row['entry_date'] !== null) {
            $modules[$mid]['items'][$iid]['completed_count']++;
            $modules[$mid]['items'][$iid]['completion_dates'][] = (string)$row['entry_date'];
            $modules[$mid]['items'][$iid]['earned_points'] += (int)$row['earned'];
        }
    }
    foreach ($modules as &$module) $module['items'] = array_values($module['items']);
    unset($module);
    return array_values($modules);
}
