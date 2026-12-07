<?php

declare(strict_types=1);

namespace Reservation\Services;

use mysqli;
use Throwable;

final class RequestRateLimiter
{
    private mysqli $db;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    public static function ipBucket(string $scope, string $remoteAddress): string
    {
        $address = filter_var($remoteAddress, FILTER_VALIDATE_IP) ? inet_pton($remoteAddress) : '';
        return $scope . ':ip:' . $address;
    }

    public function consume(int $window, array $limits): bool
    {
        $buckets = [];
        foreach ($limits as $bucket => $limit) {
            $buckets[hash('sha256', $bucket, true)] = $limit;
        }
        ksort($buckets, SORT_STRING);

        if (random_int(1, 100) === 1) {
            $this->db->query('DELETE FROM admin_login_limits WHERE expires_at <= UTC_TIMESTAMP() ORDER BY expires_at LIMIT 500');
        }

        $this->db->begin_transaction();
        try {
            $update = $this->db->prepare('INSERT INTO admin_login_limits (bucket_key, attempts, expires_at)
                VALUES (?, 1, TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP())) ON DUPLICATE KEY UPDATE
                attempts = IF(expires_at <= UTC_TIMESTAMP(), 1, attempts + 1),
                expires_at = IF(expires_at <= UTC_TIMESTAMP(), TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP()), expires_at)');
            $read = $this->db->prepare('SELECT attempts FROM admin_login_limits WHERE bucket_key = ?');
            foreach ($buckets as $key => $limit) {
                $update->bind_param('sii', $key, $window, $window);
                $update->execute();
                $read->bind_param('s', $key);
                $read->execute();
                if ((int) $read->get_result()->fetch_row()[0] > $limit) {
                    $this->db->rollback();
                    return false;
                }
            }
            $this->db->commit();
            return true;
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
    }
}
