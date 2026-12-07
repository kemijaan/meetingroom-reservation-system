<?php

declare(strict_types=1);

use Reservation\Database;
use Reservation\Services\AdminAccounts;
use Reservation\Services\AdminException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if ($argc !== 3 || stream_isatty(STDIN)) {
    fwrite(STDERR, "Penggunaan: php bin/create-first-admin.php <emel> <nama>\nSalurkan kata laluan melalui input piawai yang dilindungi.\n");
    exit(64);
}

$config = require dirname(__DIR__) . '/app/bootstrap.php';
$accounts = new AdminAccounts(Database::connect($config));
$password = rtrim(fgets(STDIN, 1026) ?: '', "\r\n");

try {
    $accounts->bootstrap($argv[2], $argv[1], $password);
    echo "Akaun pentadbir pertama telah dicipta.\n";
} catch (AdminException $error) {
    $message = match ($error->getMessage()) {
        'bootstrap_unavailable' => 'Akaun pentadbir telah wujud.',
        'invalid_password' => 'Kata laluan mesti mempunyai sekurang-kurangnya 12 aksara dan tidak melebihi 72 bait.',
        'invalid_name' => 'Nama tidak sah.',
        'invalid_email' => 'Alamat emel tidak sah.',
        default => 'Akaun pentadbir tidak dapat dicipta.',
    };
    fwrite(STDERR, $message . PHP_EOL);
    exit(2);
}
