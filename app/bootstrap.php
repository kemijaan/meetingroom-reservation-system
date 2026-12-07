<?php

declare(strict_types=1);

use Reservation\Config;
use Reservation\ErrorHandler;

require_once __DIR__ . '/ErrorHandler.php';
require_once __DIR__ . '/PrivateStorage.php';

$root = dirname(__DIR__);
ErrorHandler::register($root . '/storage');

spl_autoload_register(static function (string $class): void {
    $prefix = 'Reservation\\';
    if (str_starts_with($class, $prefix)) {
        $filename = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($filename)) {
            require_once $filename;
        }
    }
});

$config = Config::load($root);
ErrorHandler::register($config->get('APP_STORAGE_PATH'));
date_default_timezone_set($config->get('APP_TIMEZONE'));
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => '',
    'secure' => $config->get('SESSION_SECURE_COOKIE') === 'true',
    'httponly' => true,
    'samesite' => 'Lax',
]);

return $config;
