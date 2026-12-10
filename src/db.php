<?php
declare(strict_types=1);

function config(): array {
    static $c = null;
    return $c ??= require __DIR__ . '/../config.php';
}

function database_connection(bool $forMigration = false): PDO {
    $c = config();
    if ($forMigration) {
        if (empty($c['db_migrate_user']) || !array_key_exists('db_migrate_pass', $c)) {
            throw new RuntimeException('CLI migrations require db_migrate_user and db_migrate_pass in config.php');
        }
        $user = (string)$c['db_migrate_user'];
        $pass = (string)$c['db_migrate_pass'];
    } else {
        $user = (string)$c['db_user'];
        $pass = (string)$c['db_pass'];
    }

    return new PDO(
        "mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4",
        $user, $pass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
}

function db(): PDO {
    static $pdo = null;
    return $pdo ??= database_connection();
}

function migrate_database(): void {
    migrate(database_connection(true));
}

function schema_steps(): array {
    $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $legacyWeekStart = (config()['week_starts_on'] ?? 'monday') === 'sunday' ? 0 : 1;
    return [
        1 => [
            "CREATE TABLE IF NOT EXISTS credentials (
                id            INT AUTO_INCREMENT PRIMARY KEY,
                credential_id VARCHAR(512) NOT NULL UNIQUE,
                public_key    TEXT NOT NULL,
                sign_count    INT UNSIGNED NOT NULL DEFAULT 0,
                label         VARCHAR(100),
                created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_used_at  DATETIME NULL
            ) $t",
            "CREATE TABLE IF NOT EXISTS tasks (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                title      VARCHAR(255) NOT NULL,
                notes      TEXT,
                due_date   DATE NULL,
                done       TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) $t",
            "CREATE TABLE IF NOT EXISTS recovery_codes (
                id        INT AUTO_INCREMENT PRIMARY KEY,
                code_hash VARCHAR(255) NOT NULL,
                used_at   DATETIME NULL
            ) $t",
        ],
        2 => [
            "CREATE TABLE IF NOT EXISTS weeks (
                week_start   DATE PRIMARY KEY,
                budget_cents INT UNSIGNED NULL,
                points_goal  SMALLINT UNSIGNED NULL
            ) $t",
            "CREATE TABLE IF NOT EXISTS spiritual_goals (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                week_start DATE NOT NULL,
                goal_type  VARCHAR(40) NOT NULL,
                INDEX idx_goals_week (week_start)
            ) $t",
            "CREATE TABLE IF NOT EXISTS goal_checks (
                goal_id    INT NOT NULL,
                check_date DATE NOT NULL,
                PRIMARY KEY (goal_id, check_date),
                FOREIGN KEY (goal_id) REFERENCES spiritual_goals(id) ON DELETE CASCADE
            ) $t",
            "CREATE TABLE IF NOT EXISTS categories (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                name       VARCHAR(50) NOT NULL UNIQUE,
                sort_order INT NOT NULL DEFAULT 100
            ) $t",
            "CREATE TABLE IF NOT EXISTS expenses (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                expense_date DATE NOT NULL,
                amount_cents INT UNSIGNED NOT NULL,
                description  VARCHAR(255) NOT NULL DEFAULT '',
                category_id  INT NULL,
                created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_expenses_date (expense_date),
                FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
            ) $t",
            "CREATE TABLE IF NOT EXISTS point_rules (
                id      INT AUTO_INCREMENT PRIMARY KEY,
                pattern VARCHAR(100) NOT NULL,
                points  SMALLINT UNSIGNED NOT NULL
            ) $t",
            "INSERT IGNORE INTO categories (name, sort_order) VALUES
                ('Groceries',1),('Dining out',2),('Gas',3),('Household',4),
                ('Bills',5),('Entertainment',6),('Other',7)",
            "ALTER TABLE tasks
                ADD COLUMN task_date DATE NULL AFTER notes,
                ADD COLUMN points SMALLINT UNSIGNED NULL,
                ADD COLUMN points_source ENUM('manual','rule') NULL,
                ADD COLUMN completed_on DATE NULL,
                ADD INDEX idx_tasks_date (task_date),
                ADD INDEX idx_tasks_completed (completed_on)",
            "UPDATE tasks SET task_date = COALESCE(due_date, DATE(created_at)) WHERE task_date IS NULL",
            "UPDATE tasks SET completed_on = DATE(updated_at) WHERE done = 1 AND completed_on IS NULL",
            "ALTER TABLE tasks MODIFY task_date DATE NOT NULL",
        ],
        3 => [
            "CREATE TABLE IF NOT EXISTS users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(60) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) $t",
            "INSERT IGNORE INTO users (username, password_hash) VALUES ('owner', NULL)",
            "ALTER TABLE credentials ADD COLUMN user_id INT NULL",
            "ALTER TABLE tasks ADD COLUMN user_id INT NULL",
            "ALTER TABLE weeks ADD COLUMN user_id INT NULL",
            "ALTER TABLE spiritual_goals ADD COLUMN user_id INT NULL",
            "ALTER TABLE spiritual_goals ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1",
            "ALTER TABLE goal_checks ADD COLUMN user_id INT NULL",
            "ALTER TABLE recovery_codes ADD COLUMN user_id INT NULL",
            "ALTER TABLE categories ADD COLUMN user_id INT NULL",
            "ALTER TABLE expenses ADD COLUMN user_id INT NULL",
            "ALTER TABLE point_rules ADD COLUMN user_id INT NULL",
            "UPDATE credentials SET user_id = (SELECT id FROM users WHERE username = 'owner') WHERE user_id IS NULL",
            "UPDATE tasks SET user_id = (SELECT id FROM users WHERE username = 'owner') WHERE user_id IS NULL",
            "UPDATE weeks SET user_id = (SELECT id FROM users WHERE username = 'owner') WHERE user_id IS NULL",
            "UPDATE spiritual_goals SET user_id = (SELECT id FROM users WHERE username = 'owner') WHERE user_id IS NULL",
            "UPDATE categories SET user_id = (SELECT id FROM users WHERE username = 'owner') WHERE user_id IS NULL",
            "UPDATE expenses SET user_id = (SELECT id FROM users WHERE username = 'owner') WHERE user_id IS NULL",
            "UPDATE point_rules SET user_id = (SELECT id FROM users WHERE username = 'owner') WHERE user_id IS NULL",
            "UPDATE goal_checks c JOIN spiritual_goals g ON g.id = c.goal_id SET c.user_id = g.user_id WHERE c.user_id IS NULL",
            "UPDATE recovery_codes SET user_id = (SELECT id FROM users WHERE username = 'owner') WHERE user_id IS NULL",
            "ALTER TABLE credentials MODIFY user_id INT NOT NULL, ADD INDEX idx_credentials_user (user_id), ADD CONSTRAINT fk_credentials_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE",
            "ALTER TABLE tasks MODIFY user_id INT NOT NULL, ADD INDEX idx_tasks_user_date (user_id, task_date), ADD CONSTRAINT fk_tasks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE",
            "ALTER TABLE weeks MODIFY user_id INT NOT NULL, DROP PRIMARY KEY, ADD PRIMARY KEY (user_id, week_start), ADD CONSTRAINT fk_weeks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE",
            "ALTER TABLE spiritual_goals MODIFY user_id INT NOT NULL, ADD INDEX idx_spiritual_goals_owner_week (user_id, week_start), ADD UNIQUE KEY uq_spiritual_owner_id (user_id, id), ADD CONSTRAINT fk_spiritual_goals_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE",
            "ALTER TABLE goal_checks MODIFY user_id INT NOT NULL, ADD INDEX idx_goal_checks_owner (user_id, goal_id, check_date), ADD CONSTRAINT fk_goal_checks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, ADD CONSTRAINT fk_goal_checks_goal_owner FOREIGN KEY (user_id, goal_id) REFERENCES spiritual_goals(user_id, id) ON DELETE CASCADE",
            "ALTER TABLE recovery_codes MODIFY user_id INT NOT NULL, ADD INDEX idx_recovery_codes_user (user_id), ADD CONSTRAINT fk_recovery_codes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE",
            "ALTER TABLE categories MODIFY user_id INT NOT NULL, DROP INDEX name, ADD UNIQUE KEY uq_categories_user_name (user_id, name), ADD UNIQUE KEY uq_categories_owner_id (user_id, id), ADD CONSTRAINT fk_categories_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE",
            "ALTER TABLE expenses MODIFY user_id INT NOT NULL, ADD INDEX idx_expenses_user_date (user_id, expense_date), ADD CONSTRAINT fk_expenses_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, ADD CONSTRAINT fk_expenses_category_owner FOREIGN KEY (user_id, category_id) REFERENCES categories(user_id, id) ON DELETE RESTRICT",
            "ALTER TABLE point_rules MODIFY user_id INT NOT NULL, ADD INDEX idx_point_rules_user (user_id), ADD CONSTRAINT fk_point_rules_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE",
            "CREATE TABLE IF NOT EXISTS user_goal_types (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                goal_key VARCHAR(40) NOT NULL,
                label VARCHAR(80) NOT NULL,
                repeats_weekly TINYINT(1) NOT NULL DEFAULT 0,
                active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_user_goal_key (user_id, goal_key),
                INDEX idx_user_goal_types_owner (user_id, active),
                CONSTRAINT fk_user_goal_types_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) $t",
            "CREATE TABLE IF NOT EXISTS auth_throttle (
                throttle_key CHAR(64) PRIMARY KEY,
                failures SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                window_started DATETIME NOT NULL,
                locked_until DATETIME NULL
            ) $t",
        ],
        4 => [
            "ALTER TABLE spiritual_goals ADD COLUMN goal_date DATE NULL AFTER week_start",
            "ALTER TABLE spiritual_goals ADD COLUMN checked TINYINT(1) NOT NULL DEFAULT 0",
            "UPDATE spiritual_goals SET goal_date = week_start WHERE goal_date IS NULL",
            "UPDATE spiritual_goals a JOIN spiritual_goals b ON a.user_id = b.user_id AND a.goal_date = b.goal_date AND a.goal_type = b.goal_type AND a.id > b.id JOIN goal_checks c ON c.user_id = a.user_id AND c.goal_id = a.id AND c.check_date = a.goal_date SET b.checked = 1",
            "UPDATE spiritual_goals a JOIN spiritual_goals b ON a.user_id = b.user_id AND a.goal_date = b.goal_date AND a.goal_type = b.goal_type AND a.id > b.id SET b.checked = 1 WHERE a.checked = 1",
            "DELETE a FROM spiritual_goals a JOIN spiritual_goals b ON a.user_id = b.user_id AND a.goal_date = b.goal_date AND a.goal_type = b.goal_type AND a.id > b.id",
            "UPDATE spiritual_goals g SET checked = 1 WHERE EXISTS (SELECT 1 FROM goal_checks c WHERE c.user_id = g.user_id AND c.goal_id = g.id AND c.check_date = g.goal_date)",
            "ALTER TABLE spiritual_goals MODIFY goal_date DATE NOT NULL, ADD INDEX idx_spiritual_owner_date (user_id, goal_date), ADD UNIQUE KEY uq_spiritual_owner_date_type (user_id, goal_date, goal_type)",
            "ALTER TABLE user_goal_types ADD COLUMN repeats_daily TINYINT(1) NOT NULL DEFAULT 0",
            "UPDATE user_goal_types SET repeats_daily = repeats_weekly WHERE repeats_daily = 0",
            "CREATE TABLE IF NOT EXISTS points_plans (
                user_id INT NOT NULL,
                week_start DATE NOT NULL,
                points_goal SMALLINT UNSIGNED NULL,
                PRIMARY KEY (user_id, week_start),
                CONSTRAINT fk_points_plans_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) $t",
            "INSERT IGNORE INTO points_plans (user_id, week_start, points_goal) SELECT user_id, week_start, points_goal FROM weeks WHERE points_goal IS NOT NULL",
        ],
        5 => [
            "CREATE TABLE IF NOT EXISTS goal_plans (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                week_start DATE NOT NULL,
                category_key VARCHAR(40) NOT NULL,
                title VARCHAR(255) NOT NULL,
                repeats_daily TINYINT(1) NOT NULL DEFAULT 0,
                active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_goal_plans_owner_id (user_id, id),
                INDEX idx_goal_plans_user_week (user_id, week_start, active),
                CONSTRAINT fk_goal_plans_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) $t",
            "CREATE TABLE IF NOT EXISTS goal_plan_checks (
                user_id INT NOT NULL,
                goal_id INT NOT NULL,
                check_date DATE NOT NULL,
                PRIMARY KEY (user_id, goal_id, check_date),
                INDEX idx_goal_plan_checks_date (user_id, check_date),
                CONSTRAINT fk_goal_plan_checks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_goal_plan_checks_goal FOREIGN KEY (user_id, goal_id) REFERENCES goal_plans(user_id, id) ON DELETE CASCADE
            ) $t",
            "INSERT INTO goal_plans (user_id, week_start, category_key, title, repeats_daily, active)
             SELECT g.user_id, g.week_start, g.goal_type, COALESCE(t.label, g.goal_type), COALESCE(t.repeats_daily, 0), 1
             FROM spiritual_goals g LEFT JOIN user_goal_types t ON t.user_id = g.user_id AND t.goal_key = g.goal_type
             WHERE g.active = 1 AND NOT EXISTS (SELECT 1 FROM goal_plans p WHERE p.user_id = g.user_id AND p.week_start = g.week_start AND p.category_key = g.goal_type)
             GROUP BY g.user_id, g.week_start, g.goal_type, t.label, t.repeats_daily",
            "INSERT IGNORE INTO goal_plan_checks (user_id, goal_id, check_date)
             SELECT p.user_id, p.id, g.goal_date FROM goal_plans p JOIN spiritual_goals g ON g.user_id = p.user_id AND g.week_start = p.week_start AND g.goal_type = p.category_key
             WHERE g.checked = 1 AND g.goal_date BETWEEN p.week_start AND DATE_ADD(p.week_start, INTERVAL 6 DAY)",
            "INSERT IGNORE INTO goal_plan_checks (user_id, goal_id, check_date)
             SELECT DISTINCT p.user_id, p.id, c.check_date FROM goal_plans p JOIN spiritual_goals g ON g.user_id = p.user_id AND g.week_start = p.week_start AND g.goal_type = p.category_key
             JOIN goal_checks c ON c.user_id = g.user_id AND c.goal_id = g.id
             WHERE c.check_date BETWEEN p.week_start AND DATE_ADD(p.week_start, INTERVAL 6 DAY)",
        ],
        6 => [
            "ALTER TABLE users ADD COLUMN day_layout ENUM('modules','list') NOT NULL DEFAULT 'modules'",
        ],
        7 => [
            "ALTER TABLE tasks ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER done",
            "UPDATE tasks SET sort_order = id WHERE sort_order = 0",
        ],
        8 => [
            // Reserved: the Goals layout preference was removed before release.
        ],
        9 => [
            "ALTER TABLE users ADD COLUMN plan_layout ENUM('modules','list') NOT NULL DEFAULT 'modules'",
        ],
        10 => [
            "ALTER TABLE goal_plans ADD COLUMN target_count TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER repeats_daily",
            "UPDATE goal_plans SET target_count = CASE WHEN repeats_daily = 1 THEN 7 ELSE 1 END",
        ],
        11 => [
            "ALTER TABLE expenses MODIFY amount_cents BIGINT NOT NULL",
        ],
        12 => [
            "ALTER TABLE users ADD COLUMN week_starts_on TINYINT UNSIGNED NOT NULL DEFAULT $legacyWeekStart AFTER plan_layout",
        ],
        13 => [
            "ALTER TABLE users ADD COLUMN external_api_key_hash CHAR(64) NULL, ADD COLUMN external_api_enabled TINYINT(1) NOT NULL DEFAULT 0, ADD UNIQUE KEY uq_users_external_api_key_hash (external_api_key_hash)",
        ],
        14 => [
            // Repair databases where the legacy runner silently skipped the step 4 unique key on duplicate data.
            "ALTER TABLE spiritual_goals ADD UNIQUE KEY uq_spiritual_owner_date_type (user_id, goal_date, goal_type)",
        ],
        15 => [
            // User-defined custom modules (e.g. a mental health check-in) with daily checkbox inputs.
            "CREATE TABLE IF NOT EXISTS custom_modules (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                name VARCHAR(80) NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_custom_modules_owner_id (user_id, id),
                INDEX idx_custom_modules_user (user_id, active, sort_order),
                CONSTRAINT fk_custom_modules_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) $t",
            "CREATE TABLE IF NOT EXISTS custom_module_items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                module_id INT NOT NULL,
                label VARCHAR(255) NOT NULL,
                points SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                ask_detail TINYINT(1) NOT NULL DEFAULT 0,
                sort_order INT NOT NULL DEFAULT 0,
                active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_custom_items_owner_id (user_id, id),
                INDEX idx_custom_items_module (user_id, module_id, active, sort_order),
                CONSTRAINT fk_custom_items_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_custom_items_module FOREIGN KEY (user_id, module_id) REFERENCES custom_modules(user_id, id) ON DELETE CASCADE
            ) $t",
            "CREATE TABLE IF NOT EXISTS custom_module_entries (
                user_id INT NOT NULL,
                item_id INT NOT NULL,
                entry_date DATE NOT NULL,
                points SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                detail TEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, item_id, entry_date),
                INDEX idx_custom_entries_date (user_id, entry_date),
                CONSTRAINT fk_custom_entries_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_custom_entries_item FOREIGN KEY (user_id, item_id) REFERENCES custom_module_items(user_id, id) ON DELETE CASCADE
            ) $t",
        ],
        16 => [
            // Browser-side encryption metadata. The passphrase/key is never stored here.
            "ALTER TABLE users ADD COLUMN text_encryption_state TINYINT UNSIGNED NOT NULL DEFAULT 0",
            "ALTER TABLE users ADD COLUMN text_encryption_salt CHAR(22) CHARACTER SET ascii COLLATE ascii_bin NULL",
            "ALTER TABLE users ADD COLUMN text_encryption_check TEXT NULL",
            "ALTER TABLE expenses MODIFY description TEXT NOT NULL",
            "CREATE TABLE IF NOT EXISTS client_mutations (
                user_id INT NOT NULL,
                mutation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                response_json TEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, mutation_id),
                INDEX idx_client_mutations_created_at (user_id, created_at),
                CONSTRAINT fk_client_mutations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) $t",
        ],
        17 => [
            "CREATE TABLE IF NOT EXISTS lms_settings (
                user_id INT NOT NULL PRIMARY KEY,
                enabled TINYINT(1) NOT NULL DEFAULT 0,
                use_task_point_rules TINYINT(1) NOT NULL DEFAULT 1,
                CONSTRAINT fk_lms_settings_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) $t",
            "CREATE TABLE IF NOT EXISTS lms_sources (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                label VARCHAR(100) NOT NULL,
                feed_url TEXT NOT NULL,
                active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_lms_sources_owner_id (user_id, id),
                INDEX idx_lms_sources_user (user_id, active),
                CONSTRAINT fk_lms_sources_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) $t",
            "CREATE TABLE IF NOT EXISTS lms_rules (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                rule_type ENUM('exclude','points') NOT NULL,
                pattern VARCHAR(100) NOT NULL,
                points SMALLINT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_lms_rules_user_type (user_id, rule_type),
                CONSTRAINT fk_lms_rules_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) $t",
            "CREATE TABLE IF NOT EXISTS lms_assignments (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                source_id INT NOT NULL,
                external_uid VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                assignment_title TEXT NOT NULL,
                due_date DATE NOT NULL,
                points SMALLINT UNSIGNED NULL,
                points_source ENUM('manual','lms_rule','task_rule','none') NOT NULL DEFAULT 'none',
                completed TINYINT(1) NOT NULL DEFAULT 0,
                active TINYINT(1) NOT NULL DEFAULT 1,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_lms_assignment_uid (user_id, source_id, external_uid),
                INDEX idx_lms_assignment_date (user_id, due_date, active),
                CONSTRAINT fk_lms_assignment_source FOREIGN KEY (user_id, source_id) REFERENCES lms_sources(user_id, id) ON DELETE CASCADE
            ) $t",
        ],
        18 => [
            "ALTER TABLE users ADD COLUMN day_module_order TEXT NULL",
            "ALTER TABLE users ADD COLUMN plan_module_order TEXT NULL",
        ],
        19 => [
            "ALTER TABLE lms_assignments ADD COLUMN dismissed TINYINT(1) NOT NULL DEFAULT 0 AFTER active",
        ],
        20 => [
            "ALTER TABLE lms_settings ADD COLUMN combine_points TINYINT(1) NOT NULL DEFAULT 0 AFTER use_task_point_rules",
            "ALTER TABLE points_plans ADD COLUMN lms_points_goal SMALLINT UNSIGNED NULL AFTER points_goal",
            "ALTER TABLE lms_assignments ADD COLUMN completed_on DATE NULL AFTER completed",
            "UPDATE lms_assignments SET completed_on = due_date WHERE completed = 1 AND completed_on IS NULL",
        ],
        21 => [
            "ALTER TABLE lms_settings ADD COLUMN due_date_offset_days TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER combine_points",
            "ALTER TABLE lms_assignments ADD COLUMN source_due_date DATE NULL AFTER due_date",
            "ALTER TABLE lms_assignments ADD COLUMN due_date_override DATE NULL AFTER source_due_date",
            "UPDATE lms_assignments SET source_due_date = due_date WHERE source_due_date IS NULL",
        ],
        22 => [
            "ALTER TABLE users ADD COLUMN session_version BIGINT UNSIGNED NOT NULL DEFAULT 1",
            "ALTER TABLE users ADD COLUMN external_api_last_request_at DATETIME(6) NULL",
            "ALTER TABLE users ADD COLUMN data_version BIGINT UNSIGNED NOT NULL DEFAULT 0",
            "UPDATE users u LEFT JOIN meta m ON m.k = CONCAT('data_version_', u.id) SET u.data_version = CAST(COALESCE(m.v, '0') AS UNSIGNED)",
            "DELETE m FROM meta m LEFT JOIN users u ON m.k = CONCAT('data_version_', u.id) WHERE LEFT(m.k, 13) = 'data_version_' AND u.id IS NULL",
            "ALTER TABLE lms_sources ADD COLUMN last_fetched_at DATETIME NULL",
            "ALTER TABLE tasks ADD INDEX idx_tasks_owner_done_completed (user_id, done, completed_on)",
        ],
        23 => [
            "ALTER TABLE users ADD COLUMN day_module_layouts TEXT NULL",
            "ALTER TABLE users ADD COLUMN plan_module_layouts TEXT NULL",
            "ALTER TABLE custom_modules ADD COLUMN module_type ENUM('daily_check','simple_list') NOT NULL DEFAULT 'daily_check' AFTER name",
            "ALTER TABLE custom_module_items ADD COLUMN repeat_mode ENUM('none','daily','weekly') NOT NULL DEFAULT 'none' AFTER ask_detail, ADD COLUMN starts_on DATE NULL AFTER repeat_mode, ADD COLUMN planned_week_start DATE NULL AFTER starts_on, ADD INDEX idx_custom_items_schedule (user_id, module_id, active, repeat_mode, starts_on, planned_week_start)",
        ],
        24 => [
            "ALTER TABLE custom_modules MODIFY module_type ENUM('daily_check','simple_list','shopping_list') NOT NULL DEFAULT 'daily_check'",
            "ALTER TABLE custom_module_items ADD COLUMN checked TINYINT(1) NOT NULL DEFAULT 0 AFTER active",
        ],
        25 => [
            // External API key scope: read, write, or full (existing keys keep full access).
            "ALTER TABLE users ADD COLUMN external_api_scope ENUM('read','write','full') NOT NULL DEFAULT 'full'",
        ],
        26 => require __DIR__ . '/sync_migration.php',
    ];
}

function migrate(PDO $pdo): void {
    $lock = $pdo->query("SELECT GET_LOCK('strivetostride_migrate', 15)")->fetchColumn();
    if ((int)$lock !== 1) throw new RuntimeException('Could not acquire the database migration lock');
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS meta (
            k VARCHAR(50) PRIMARY KEY,
            v VARCHAR(255) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
            version INT UNSIGNED PRIMARY KEY,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $currentVersion = (int)$pdo->query('SELECT COALESCE(MAX(version), 0) FROM schema_migrations')->fetchColumn();
        $legacyVersion = (int)$pdo->query("SELECT v FROM meta WHERE k = 'schema_version'")->fetchColumn();
        if ($legacyVersion > $currentVersion) {
            // Adopt the legacy runner's last recorded version as the baseline.
            $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$legacyVersion]);
            $currentVersion = $legacyVersion;
        }

        $steps = schema_steps();
        foreach ($steps as $n => $sqls) {
            if ($n <= $currentVersion) continue;
            foreach ($sqls as $sql) {
                try {
                    $pdo->exec($sql);
                } catch (PDOException $e) {
                    // These MySQL errors indicate a schema object from this statement already exists.
                    // Duplicate data (1062) and all other failures remain fatal for operator review.
                    if (!in_array((int)($e->errorInfo[1] ?? 0), [1060, 1061, 1826], true)) {
                        throw new RuntimeException("Migration step $n failed: " . $e->getMessage(), 0, $e);
                    }
                }
            }
            $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$n]);
            $pdo->prepare("INSERT INTO meta (k, v) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([(string)$n]);
        }
    } finally {
        $released = $pdo->query("SELECT RELEASE_LOCK('strivetostride_migrate')")->fetchColumn();
        if ((int)$released !== 1) error_log('The database migration lock could not be released cleanly');
    }
}
