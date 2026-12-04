<?php

declare(strict_types=1);

// Daily retention maintenance for the NexaPOS shop (sync) server, started by a DirectAdmin cron job.
// It does the same work as the "run_maintenance" API action, but runs on the server itself, so it
// needs no admin secret and no web request. It refuses to run from the web.
// It also checks every shop's license with the license server (LicenseCheck): a failure there is
// reported in the result, never fatal, and never changes what a shop had.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

spl_autoload_register(function (string $class): void {
    $prefix = 'Platform\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $path = __DIR__ . '/../app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

use Platform\Core\Database;
use Platform\Services\LicenseCheck;
use Platform\Services\MaintenanceService;

$statusFile = __DIR__ . '/../storage/maintenance-last-run.json';
try {
    $pdo = Database::connection();
    $platformConfig = require __DIR__ . '/../config/platform.php';
    $deleted = (new MaintenanceService($pdo, $platformConfig))->run();
    try {
        $licenses = (new LicenseCheck($pdo, $platformConfig))->refresh();
    } catch (Throwable $e) {
        $licenses = ['error' => get_class($e) . ': ' . $e->getMessage()];
    }
    $result = ['ok' => true, 'finished_utc' => gmdate('c'), 'php' => PHP_VERSION, 'deleted' => $deleted, 'licenses' => $licenses];
} catch (Throwable $e) {
    $result = ['ok' => false, 'finished_utc' => gmdate('c'), 'php' => PHP_VERSION, 'error' => get_class($e) . ': ' . $e->getMessage()];
}
$line = json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";
@file_put_contents($statusFile, $line);
echo $line;
exit($result['ok'] ? 0 : 1);
