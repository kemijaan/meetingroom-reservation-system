<?php

declare(strict_types=1);

namespace Reservation;

use mysqli;
use RuntimeException;

final class Database
{
    public static function connect(Config $config): mysqli
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $connection = mysqli_init();
        if ($connection === false) {
            throw new RuntimeException('Cannot initialize the database client');
        }

        $connection->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $connection->real_connect(
            $config->get('DB_HOST'),
            $config->get('DB_USER'),
            $config->get('DB_PASSWORD'),
            $config->get('DB_NAME'),
            $config->integer('DB_PORT', 1, 65535),
            $config->get('DB_SOCKET') ?: null
        );
        $connection->set_charset('utf8mb4');
        $connection->query("SET SESSION time_zone = '+00:00'");
        $connection->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $connection->query('SET SESSION foreign_key_checks = 1');

        if (stripos($connection->server_info, 'MariaDB') !== false) {
            $connection->query('SET SESSION check_constraint_checks = 1');
        }

        return $connection;
    }

    public static function executeFile(mysqli $connection, string $filename): void
    {
        $connection->multi_query(file_get_contents($filename));
        do {
            $result = $connection->store_result();
            if ($result !== false) {
                $result->free();
            }
        } while ($connection->more_results() && $connection->next_result());
    }
}
