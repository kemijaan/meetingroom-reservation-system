<?php

declare(strict_types=1);

use Reservation\Database;
use Reservation\Services\LegacyAttachments;
use Reservation\Services\LegacyMigration;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if ($argc > 2 || ($argc === 2 && !in_array($argv[1], ['--preflight', '--apply'], true))) {
    fwrite(STDERR, "Usage: php bin/migrate.php [--preflight|--apply]\n");
    exit(64);
}

$config = require dirname(__DIR__) . '/app/bootstrap.php';
$migration = new LegacyMigration(
    Database::connect($config),
    new LegacyAttachments($config->get('LEGACY_UPLOAD_PATH'), $config->get('APP_STORAGE_PATH')),
    dirname(__DIR__) . '/database/migrations'
);
$report = ($argv[1] ?? '--preflight') === '--apply' ? $migration->apply() : $migration->preflight();
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
exit($report['status'] === 'blocked' ? 2 : 0);
