<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../../src/bootstrap.php';

$pdo = db();
$throttles = $pdo->exec('DELETE FROM auth_throttle WHERE window_started < DATE_SUB(NOW(), INTERVAL 1 DAY)');
$mutations = $pdo->exec('DELETE FROM client_mutations WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)');

$sessionPath = (string)(config()['session_path'] ?? (__DIR__ . '/sessions'));
$cutoff = time() - (SESSION_MAX_AGE_DAYS * 86400);
$sessions = 0;
if (is_dir($sessionPath)) {
    foreach (glob($sessionPath . '/sess_*') ?: [] as $file) {
        if (is_file($file) && filemtime($file) < $cutoff && @unlink($file)) $sessions++;
    }
}

fwrite(STDOUT, "Removed $throttles expired throttle rows, $mutations old mutation rows, and $sessions expired session files.\n");
