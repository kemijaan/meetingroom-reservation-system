<?php

declare(strict_types=1);

use Reservation\Database;
use Reservation\Services\ReservationException;
use Reservation\Services\ReservationService;

if (PHP_SAPI !== 'cli' || $argc !== 2 || getenv('APP_ENV') !== 'test' || getenv('DB_HOST') !== '127.0.0.1'
    || !in_array(getenv('DB_NAME'), ['phase3_reservations', 'phase4_management'], true) || !getenv('RESERVATION_TEST_DATA_DIR')) {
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

$work = json_decode(base64_decode($argv[1], true), true, 512, JSON_THROW_ON_ERROR);
$service = new ReservationService($db, $config);
echo 'ready ' . $db->query('SELECT CONNECTION_ID()')->fetch_row()[0] . PHP_EOL;
fflush(STDOUT);
try {
    $outcome = match ($work['action']) {
        'approve' => $service->approve($work['actor'], $work['id'], 1),
        'admin' => $service->createByAdministrator($work['actor'], $work['input'], $work['key']),
        'public' => $service->submit($work['input'], $work['key']),
        'edit' => $service->edit($work['actor'], $work['id'], $work['version'] ?? 1, $work['input']),
    };
    echo ($outcome['replayed'] ?? false) ? "replayed\n" : "committed\n";
} catch (ReservationException $error) {
    echo $error->getMessage() . PHP_EOL;
}
