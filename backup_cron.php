<?php
// Run by Windows Task Scheduler: php.exe backup_cron.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Command line only.');
}
require_once __DIR__ . '/includes/auth.php';

try {
    $path = run_due_local_backup($pdo);
    echo $path === null
        ? "Nothing to do: no backup is due.\n"
        : 'Backup created: ' . basename($path) . "\n";
} catch (Throwable $ex) {
    fwrite(STDERR, 'Backup failed: ' . $ex->getMessage() . "\n");
    exit(1);
}