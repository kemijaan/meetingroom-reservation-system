<?php

declare(strict_types=1);

namespace Reservation;

use ErrorException;
use Throwable;

final class ErrorHandler
{
    public static function register(string $storagePath): void
    {
        ini_set('display_errors', '0');
        ini_set('zend.exception_ignore_args', '1');

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }

            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler(static function (Throwable $error) use ($storagePath): void {
            self::log($storagePath, $error);
            $message = "Operasi gagal. Sila semak log aplikasi.\n";
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, $message);
            } else {
                if (!headers_sent()) {
                    http_response_code(500);
                    header('Content-Type: text/plain; charset=utf-8');
                }
                echo $message;
            }
            exit(1);
        });
    }

    public static function log(string $storagePath, Throwable $error): void
    {
        $directory = PrivateStorage::directory($storagePath, 'logs', true);
        if ($directory !== null) {
            $log = $directory . '/app.log';
            if (is_link($log) || (file_exists($log) && !is_file($log))) {
                return;
            }
            $message = str_replace(["\r", "\n", "\0"], ['\\r', '\\n', '\\0'], $error->getMessage());
            $entry = sprintf("[%s] %s: %s (%s:%d)\n", gmdate('c'), get_class($error), $message, $error->getFile(), $error->getLine());
            @error_log($entry, 3, $log);
        }
    }
}
