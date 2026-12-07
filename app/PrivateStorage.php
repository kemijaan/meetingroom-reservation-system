<?php

declare(strict_types=1);

namespace Reservation;

final class PrivateStorage
{
    public static function directory(string $root, string $child, bool $create = false): ?string
    {
        $path = $root . '/' . $child;
        $resolvedRoot = realpath($root);
        if (is_link($root) || is_link($path) || ($resolvedRoot !== false && self::comparable($resolvedRoot) !== self::comparable($root))) {
            return null;
        }
        if (!is_dir($path) && (!$create || (!@mkdir($path, 0700, true) && !is_dir($path)))) {
            return null;
        }
        $resolved = realpath($path);
        if ($resolved === false || self::comparable($resolved) !== self::comparable($path)) {
            return null;
        }
        return $resolved;
    }

    private static function comparable(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    }
}
