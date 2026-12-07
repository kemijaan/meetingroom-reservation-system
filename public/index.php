<?php

declare(strict_types=1);

use Reservation\Database;
use Reservation\Http\AdminController;
use Reservation\Http\AdminSession;
use Reservation\Http\ReservationController;
use Reservation\Repositories\AdminRepository;

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header_remove('X-Powered-By');

$config = require dirname(__DIR__) . '/app/bootstrap.php';
if ($config->get('APP_ENV') === 'production') {
    $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $public = realpath(__DIR__);
    $correctRoot = $documentRoot !== false && $public !== false
        && (PHP_OS_FAMILY === 'Windows' ? strcasecmp($documentRoot, $public) === 0 : $documentRoot === $public);
    if (!$correctRoot) {
        throw new RuntimeException('Production document root must be the public directory');
    }
    if (!in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Sambungan HTTPS diperlukan.\n";
        return;
    }
    header('Strict-Transport-Security: max-age=31536000');
}

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST' && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $config->integer('UPLOAD_MAX_BYTES', 1) + 262144) {
    http_response_code(413);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Saiz permintaan melebihi had.\n";
    return;
}

$db = Database::connect($config);
$page = $_GET['page'] ?? '';
$page = is_string($page) ? $page : 'invalid';
$page = $page === '' ? 'home' : $page;

if ($page === 'calendar') {
    (new ReservationController($db, $config))->calendar($method, $_GET);
    return;
}

$session = new AdminSession($config, new AdminRepository($db));
if ($page === 'status') {
    (new ReservationController($db, $config))->lookupStatus($session, $method, $_POST, $_SERVER['REMOTE_ADDR'] ?? '');
    return;
}
if (in_array($page, ['home', 'reserve', 'overview', 'admin-calendar', 'applications', 'admin-reservations', 'reservation', 'reservation-attachment', 'activity-log'], true)) {
    (new ReservationController($db, $config))->handle($session, $method, $page, $_GET, $_POST, $_FILES, (int) ($_SERVER['CONTENT_LENGTH'] ?? 0));
    return;
}

(new AdminController($db, $config, $session))->handle($method, $page, $_POST, $_SERVER['REMOTE_ADDR'] ?? '');
