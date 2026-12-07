<?php

declare(strict_types=1);

namespace Reservation\Services;

use mysqli;
use mysqli_sql_exception;
use Reservation\Repositories\AdminRepository;
use Reservation\Repositories\AuditRepository;
use Throwable;

final class AdminAccounts
{
    private mysqli $db;
    private AdminRepository $accounts;
    private AuditRepository $audit;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
        $this->accounts = new AdminRepository($db);
        $this->audit = new AuditRepository($db);
    }

    public function bootstrap(string $name, string $email, string $password): int
    {
        [$name, $email] = $this->details($name, $email);
        $hash = AdminPasswords::hash($password);

        return $this->transaction(function (array $accounts) use ($name, $email, $hash): int {
            if ($accounts !== []) {
                throw new AdminException('bootstrap_unavailable');
            }
            $id = $this->accounts->insert($name, $email, $hash);
            $this->audit->recordAdminChange($id, 'admin_account_created', $id, null,
                ['display_name' => $name, 'email' => $email, 'is_active' => true, 'source' => 'cli_bootstrap']);
            return $id;
        });
    }

    public function create(array $actor, string $name, string $email, string $password): int
    {
        [$name, $email] = $this->details($name, $email);
        $hash = AdminPasswords::hash($password);

        return $this->transaction(function (array $accounts) use ($actor, $name, $email, $hash): int {
            $admin = $this->authorize($accounts, $actor);
            $id = $this->accounts->insert($name, $email, $hash);
            $this->audit->recordAdminChange((int) $admin['id'], 'admin_account_created', $id, null,
                ['display_name' => $name, 'email' => $email, 'is_active' => true]);
            return $id;
        });
    }

    public function edit(array $actor, int $id, string $name, string $email): void
    {
        [$name, $email] = $this->details($name, $email);
        $this->transaction(function (array $accounts) use ($actor, $id, $name, $email): void {
            $admin = $this->authorize($accounts, $actor);
            $target = $this->target($accounts, $id);
            if ($target['display_name'] === $name && $target['email'] === $email) {
                return;
            }

            $this->accounts->updateDetails($id, $name, $email);
            $this->audit->recordAdminChange((int) $admin['id'], 'admin_account_modified', $id,
                ['display_name' => $target['display_name'], 'email' => $target['email']],
                ['display_name' => $name, 'email' => $email]);
        });
    }

    public function setActive(array $actor, int $id, bool $active): void
    {
        $this->transaction(function (array $accounts) use ($actor, $id, $active): void {
            $admin = $this->authorize($accounts, $actor);
            $target = $this->target($accounts, $id);
            if ((bool) $target['is_active'] === $active) {
                return;
            }

            if (!$active) {
                $remaining = array_filter($accounts, static fn (array $row): bool =>
                    (int) $row['id'] !== $id && (bool) $row['is_active'] && $row['password_reset_digest'] === null);
                if ($remaining === []) {
                    throw new AdminException('last_active_admin');
                }
            }

            $this->accounts->updateActive($id, $active);
            $action = $active ? 'admin_account_activated' : 'admin_account_deactivated';
            $this->audit->recordAdminChange((int) $admin['id'], $action, $id, ['is_active' => !$active], ['is_active' => $active]);
        });
    }

    public function changePassword(array $actor, string $current, string $password): int
    {
        return $this->transaction(function (array $accounts) use ($actor, $current, $password): int {
            $admin = $this->authorize($accounts, $actor);
            $this->confirmPassword($admin, $current);
            $id = (int) $admin['id'];
            $this->accounts->updatePassword($id, AdminPasswords::hash($password));
            $this->audit->recordAdminChange($id, 'admin_password_changed', $id);
            return (int) $admin['session_version'] + 1;
        });
    }

    public function issueReset(array $actor, int $id, string $current, int $lifetime): string
    {
        return $this->transaction(function (array $accounts) use ($actor, $id, $current, $lifetime): string {
            $admin = $this->authorize($accounts, $actor);
            $target = $this->target($accounts, $id);
            if ((int) $admin['id'] === $id || !(bool) $target['is_active']) {
                throw new AdminException('reset_unavailable');
            }
            $this->confirmPassword($admin, $current);

            $code = bin2hex(random_bytes(32));
            $this->accounts->startReset($id, hash('sha256', $code, true), $lifetime);
            $this->audit->recordAdminChange((int) $admin['id'], 'admin_password_reset_issued', $id);

            return $code;
        });
    }

    public function completeReset(string $code, string $password): void
    {
        $code = trim($code);
        if (!preg_match('/^[a-f0-9]{64}$/D', $code)) {
            throw new AdminException('invalid_reset');
        }
        $digest = hash('sha256', $code, true);
        $id = $this->accounts->findResetTarget($digest);
        if ($id === null) {
            throw new AdminException('invalid_reset');
        }

        $this->transaction(function (array $accounts) use ($id, $digest, $password): void {
            $account = $accounts[$id] ?? null;
            $now = $this->db->query('SELECT UTC_TIMESTAMP()')->fetch_row()[0];
            if ($account === null || !(bool) $account['is_active'] || $account['password_reset_digest'] === null
                || $account['password_reset_expires_at'] === null || $account['password_reset_expires_at'] <= $now
                || !hash_equals($account['password_reset_digest'], $digest)) {
                throw new AdminException('invalid_reset');
            }
            $this->accounts->updatePassword($id, AdminPasswords::hash($password));
            $this->audit->recordAdminChange($id, 'admin_password_reset_completed', $id);
        });
    }

    private function transaction(callable $work)
    {
        $this->db->begin_transaction();
        try {
            $result = $work($this->accounts->lockAccounts());
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            $this->db->rollback();
            if ($error instanceof mysqli_sql_exception && $error->getCode() === 1062) {
                throw new AdminException('duplicate_email');
            }
            throw $error;
        }
    }

    private function authorize(array $accounts, array $actor): array
    {
        $admin = $accounts[(int) $actor['id']] ?? null;
        if ($admin === null || !(bool) $admin['is_active'] || $admin['password_reset_digest'] !== null
            || (int) $admin['session_version'] !== (int) $actor['session_version']) {
            throw new AdminException('unauthorized');
        }
        return $admin;
    }

    private function target(array $accounts, int $id): array
    {
        if (!isset($accounts[$id])) {
            throw new AdminException('account_missing');
        }
        return $accounts[$id];
    }

    private function details(string $name, string $email): array
    {
        $name = trim($name);
        $email = strtolower(trim($email));
        if (!preg_match('/^[^\p{Cc}]{1,255}$/uD', $name)) {
            throw new AdminException('invalid_name');
        }
        if (strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new AdminException('invalid_email');
        }
        return [$name, $email];
    }

    private function confirmPassword(array $admin, string $password): void
    {
        if (!AdminPasswords::verify($password, $admin['password_hash'])) {
            throw new AdminException('invalid_current_password');
        }
    }
}
