<?php

declare(strict_types=1);

namespace Reservation\Repositories;

use mysqli;

final class AdminRepository
{
    private mysqli $db;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    public function findByEmail(string $email): ?array
    {
        $statement = $this->db->prepare('SELECT id, password_hash, is_active, session_version, password_reset_digest IS NOT NULL AS reset_pending
            FROM admin_accounts WHERE email = ?');
        $statement->bind_param('s', $email);
        $statement->execute();

        return $statement->get_result()->fetch_assoc();
    }

    public function findSession(int $id, int $version, bool $lock = false): ?array
    {
        $statement = $this->db->prepare('SELECT id, display_name, email, session_version FROM admin_accounts
            WHERE id = ? AND session_version = ? AND is_active = 1 AND password_reset_digest IS NULL'
            . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $statement->bind_param('ii', $id, $version);
        $statement->execute();

        return $statement->get_result()->fetch_assoc();
    }

    public function listAccounts(): array
    {
        return $this->db->query('SELECT id, display_name, email, is_active, password_reset_digest IS NOT NULL AS reset_pending
            FROM admin_accounts ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    }

    public function findResetTarget(string $digest): ?int
    {
        $statement = $this->db->prepare('SELECT id FROM admin_accounts
            WHERE password_reset_digest = ? AND is_active = 1 AND password_reset_expires_at > UTC_TIMESTAMP()');
        $statement->bind_param('s', $digest);
        $statement->execute();
        $result = $statement->get_result()->fetch_row();

        return $result === null ? null : (int) $result[0];
    }

    public function lockAccounts(): array
    {
        $rows = $this->db->query('SELECT id, display_name, email, is_active, session_version, password_hash, password_reset_digest,
            password_reset_expires_at FROM admin_accounts ORDER BY id FOR UPDATE')->fetch_all(MYSQLI_ASSOC);

        return array_column($rows, null, 'id');
    }

    public function insert(string $name, string $email, string $hash): int
    {
        $statement = $this->db->prepare('INSERT INTO admin_accounts (display_name, email, password_hash) VALUES (?, ?, ?)');
        $statement->bind_param('sss', $name, $email, $hash);
        $statement->execute();

        return (int) $this->db->insert_id;
    }

    public function updateDetails(int $id, string $name, string $email): void
    {
        $statement = $this->db->prepare('UPDATE admin_accounts SET display_name = ?, email = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?');
        $statement->bind_param('ssi', $name, $email, $id);
        $statement->execute();
    }

    public function updateActive(int $id, bool $active): void
    {
        $status = (int) $active;
        $statement = $this->db->prepare('UPDATE admin_accounts SET is_active = ?, session_version = session_version + 1,
            password_reset_expires_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?');
        $statement->bind_param('ii', $status, $id);
        $statement->execute();
    }

    public function updatePassword(int $id, string $hash): void
    {
        $statement = $this->db->prepare('UPDATE admin_accounts SET password_hash = ?, session_version = session_version + 1,
            password_reset_digest = NULL, password_reset_expires_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?');
        $statement->bind_param('si', $hash, $id);
        $statement->execute();
    }

    public function startReset(int $id, string $digest, int $lifetime): void
    {
        $statement = $this->db->prepare('UPDATE admin_accounts SET password_reset_digest = ?,
            password_reset_expires_at = TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP()), session_version = session_version + 1,
            updated_at = UTC_TIMESTAMP() WHERE id = ?');
        $statement->bind_param('sii', $digest, $lifetime, $id);
        $statement->execute();
    }
}
