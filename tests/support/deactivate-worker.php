<?php

declare(strict_types=1);

use Reservation\Database;
use Reservation\Services\AdminAccounts;
use Reservation\Services\AdminException;

if (PHP_SAPI !== 'cli' || $argc !== 3 || getenv('APP_ENV') !== 'test' || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_NAME') !== 'phase2_concurrency' || !getenv('RESERVATION_TEST_DATA_DIR')) {
    exit(1);
}

$root = dirname(__DIR__, 2);
$config = require $root . '/app/bootstrap.php';
$db = Database::connect($config);
$expected = realpath(getenv('RESERVATION_TEST_DATA_DIR'));
if ($expected === false || dirname(dirname($expected)) !== realpath($root . '/.local')
    || realpath($db->query('SELECT @@datadir')->fetch_row()[0]) !== $expected) {
    exit(1);
}

echo 'ready ' . $db->query('SELECT CONNECTION_ID()')->fetch_row()[0] . PHP_EOL;
fflush(STDOUT);
try {
    (new AdminAccounts($db))->setActive(['id' => (int) $argv[1], 'session_version' => 1], (int) $argv[2], false);
    echo "committed\n";
} catch (AdminException $error) {
    echo $error->getMessage() . PHP_EOL;
}
