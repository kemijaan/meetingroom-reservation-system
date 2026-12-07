<?php

declare(strict_types=1);

namespace Reservation;

use DateTimeZone;
use InvalidArgumentException;

final class Config
{
    private array $values;

    private function __construct(string $root, array $values)
    {
        $this->values = $values;

        if (!in_array($this->get('APP_ENV'), ['development', 'test', 'production'], true)) {
            throw new InvalidArgumentException('Invalid APP_ENV');
        }

        new DateTimeZone($this->get('APP_TIMEZONE'));
        $this->integer('DB_PORT', 1, 65535);
        $this->integer('UPLOAD_MAX_BYTES', 1, PHP_INT_MAX - 262144);
        $this->integer('SESSION_IDLE_SECONDS', 1);
        $this->integer('SESSION_ABSOLUTE_SECONDS', 1);
        $this->integer('LOGIN_WINDOW_SECONDS', 1, 86400);
        $this->integer('LOGIN_ACCOUNT_ATTEMPTS', 1, 1000);
        $this->integer('LOGIN_IP_ATTEMPTS', 1, 10000);
        $this->integer('PASSWORD_RESET_SECONDS', 1, 3600);
        if (!in_array($this->get('SESSION_SECURE_COOKIE'), ['true', 'false'], true)) {
            throw new InvalidArgumentException('Invalid SESSION_SECURE_COOKIE');
        }
        if ($this->get('APP_ENV') === 'production' && $this->get('SESSION_SECURE_COOKIE') !== 'true') {
            throw new InvalidArgumentException('Production sessions require secure cookies');
        }

        foreach (['DB_HOST', 'DB_NAME', 'DB_USER'] as $key) {
            if ($this->get($key) === '') {
                throw new InvalidArgumentException('Missing configuration value ' . $key);
            }
        }

        foreach (['APP_STORAGE_PATH', 'LEGACY_UPLOAD_PATH'] as $key) {
            $this->values[$key] = self::absolutePath($root, $this->get($key));
        }
        $public = self::absolutePath($root, 'public');
        $storage = $this->get('APP_STORAGE_PATH');
        $legacy = $this->get('LEGACY_UPLOAD_PATH');
        if (self::within($storage, $public) || self::within($public, $storage) || self::within($legacy, $public)
            || self::within($storage, $legacy) || self::within($legacy, $storage)) {
            throw new InvalidArgumentException('Private storage must be separate from the web root and legacy uploads');
        }
    }

    public static function load(string $root): self
    {
        $values = [
            'APP_ENV' => 'development',
            'APP_TIMEZONE' => 'Asia/Kuching',
            'APP_STORAGE_PATH' => 'storage',
            'LEGACY_UPLOAD_PATH' => 'uploads',
            'UPLOAD_MAX_BYTES' => '5242880',
            'SESSION_IDLE_SECONDS' => '1800',
            'SESSION_ABSOLUTE_SECONDS' => '28800',
            'SESSION_SECURE_COOKIE' => 'true',
            'LOGIN_WINDOW_SECONDS' => '900',
            'LOGIN_ACCOUNT_ATTEMPTS' => '5',
            'LOGIN_IP_ATTEMPTS' => '30',
            'PASSWORD_RESET_SECONDS' => '900',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_SOCKET' => '',
            'DB_NAME' => '',
            'DB_USER' => '',
            'DB_PASSWORD' => '',
        ];
        $filename = $root . '/.env';

        if (is_file($filename)) {
            foreach (file($filename, FILE_IGNORE_NEW_LINES) as $index => $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') {
                    continue;
                }
                if (!preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/D', $line, $matches)) {
                    throw new InvalidArgumentException('Invalid .env entry at line ' . ($index + 1));
                }
                [, $key, $value] = $matches;
                if (array_key_exists($key, $values)) {
                    $value = trim($value);
                    if (strlen($value) >= 2 && in_array($value[0], ['"', "'"], true) && $value[0] === substr($value, -1)) {
                        $value = substr($value, 1, -1);
                    }
                    $values[$key] = $value;
                }
            }
        }

        foreach ($values as $key => $default) {
            $value = getenv($key);
            if ($value !== false) {
                $values[$key] = $value;
            }
        }

        return new self($root, $values);
    }

    public function get(string $key): string
    {
        return $this->values[$key];
    }

    public function integer(string $key, int $min, int $max = PHP_INT_MAX): int
    {
        $number = filter_var($this->get($key), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
        ]);
        if ($number === false) {
            throw new InvalidArgumentException('Invalid integer configuration value ' . $key);
        }

        return $number;
    }

    private static function absolutePath(string $root, string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if ($path === '' || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
            throw new InvalidArgumentException('Invalid storage path');
        }
        if (!preg_match('~^(?:/|[A-Za-z]:/)~', $path)) {
            $path = $root . '/' . $path;
        }
        $path = str_replace('\\', '/', $path);
        $ancestor = $path;
        $suffix = '';
        while (($resolved = realpath($ancestor)) === false) {
            $suffix = '/' . basename($ancestor) . $suffix;
            $parent = dirname($ancestor);
            if ($parent === $ancestor) {
                throw new InvalidArgumentException('Storage path has no accessible parent');
            }
            $ancestor = $parent;
        }

        return rtrim(str_replace('\\', '/', $resolved), '/') . $suffix;
    }

    private static function within(string $path, string $parent): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $path = strtolower($path);
            $parent = strtolower($parent);
        }

        return $path === $parent || str_starts_with($path, $parent . '/');
    }
}
