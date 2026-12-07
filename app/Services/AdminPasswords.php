<?php

declare(strict_types=1);

namespace Reservation\Services;

final class AdminPasswords
{
    public static function hash(string $password): string
    {
        if (strlen($password) > 72 || str_contains($password, "\0") || !preg_match('/^.{12,}$/usD', $password)) {
            throw new AdminException('invalid_password');
        }

        return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function verify(string $password, string $hash): bool
    {
        return strlen($password) <= 1024 && !str_contains($password, "\0") && password_verify($password, $hash);
    }
}
